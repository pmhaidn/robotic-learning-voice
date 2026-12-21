<?php
/** Giáo viên: kết quả một bài kiểm tra — điểm từng học sinh, phổ điểm, câu hỏi khó */
$u = require_role('teacher', 'admin');
$lid = input_int('lesson');
$l = row("SELECT l.*, ch.course_id, co.title course_title, co.teacher_id FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE l.id = ? AND l.type = 'quiz'", [$lid]);
// Giáo viên chủ nhiệm lớp có gắn khóa này (khóa của trung tâm) cũng xem được kết quả của học sinh lớp mình
$ownCls = $l && $u['role'] === 'teacher' && !can_manage_course($u, $l) ? array_map('intval', array_column(rows('SELECT cl.id FROM class_courses cc JOIN classes cl ON cl.id = cc.class_id WHERE cc.course_id = ? AND cl.teacher_id = ?', [$l['course_id'], $u['id']]), 'id')) : null;
if (!$l || (!can_manage_course($u, $l) && !$ownCls)) { http_response_code(404); render_error(404, 'Bài kiểm tra không tồn tại hoặc bạn không có quyền xem.'); return; }
$courseId = (int)$l['course_id'];
$set = quiz_settings($lid);
$classes = rows('SELECT cl.id, cl.name FROM class_courses cc JOIN classes cl ON cl.id = cc.class_id WHERE cc.course_id = ?' . ($ownCls ? ' AND cl.id IN (' . implode(',', $ownCls) . ')' : '') . ' ORDER BY cl.name', [$courseId]);
$classId = input_int('class');
if ($classId && !in_array($classId, array_map('intval', array_column($classes, 'id')), true)) $classId = 0;
$self = url('t_results', array_filter(['lesson' => $lid, 'class' => $classId]));

if (is_post() && input('action') !== 'ai_analyze') {
    verify_csrf();
    if (input('action') === 'reset') {
        $sid = input_int('student_id');
        if ($ownCls && !val('SELECT 1 FROM class_students WHERE student_id = ? AND class_id IN (' . implode(',', $ownCls) . ')', [$sid])) redirect($self);
        $n = q('DELETE FROM quiz_attempts WHERE lesson_id = ? AND user_id = ?', [$lid, $sid])->rowCount();
        notify([$sid], 'Bạn được làm lại: ' . $l['title'], 'Giáo viên đã cho bạn làm lại bài kiểm tra từ đầu.', url('lesson', ['id' => $lid]), 'info');
        flash('success', "Đã xóa $n lượt làm. Học sinh có thể làm lại từ đầu.");
    }
    redirect($self);
}

$students = rows('SELECT DISTINCT us.id, us.name, us.email, us.avatar_color FROM class_courses cc JOIN class_students cs ON cs.class_id = cc.class_id JOIN users us ON us.id = cs.student_id
                   WHERE cc.course_id = ?' . ($classId ? ' AND cc.class_id = ' . $classId : ($ownCls ? ' AND cc.class_id IN (' . implode(',', $ownCls) . ')' : '')) . ' ORDER BY us.name', [$courseId]);
$sids = array_map('intval', array_column($students, 'id'));
$atts = $sids ? rows('SELECT * FROM quiz_attempts WHERE lesson_id = ? AND submitted_at IS NOT NULL AND user_id IN (' . in_list($sids) . ') ORDER BY id', array_merge([$lid], $sids)) : [];
$open = $sids ? array_flip(array_map('intval', array_column(rows('SELECT user_id FROM quiz_attempts WHERE lesson_id = ? AND submitted_at IS NULL AND user_id IN (' . in_list($sids) . ')', array_merge([$lid], $sids)), 'user_id'))) : [];
$by = [];
foreach ($atts as $a) $by[(int)$a['user_id']][] = $a;
foreach ($students as &$s) {
    $mine = $by[(int)$s['id']] ?? [];
    $s['n'] = count($mine);
    $s['best'] = $mine ? max(array_map(fn($a) => (int)$a['percent'], $mine)) : null;
    $bestAtt = null;
    foreach ($mine as $a) if (!$bestAtt || (int)$a['percent'] > (int)$bestAtt['percent']) $bestAtt = $a;
    $s['best_att'] = $bestAtt;
    $s['last'] = $mine ? end($mine) : null;
    $s['passed'] = (bool)array_filter($mine, fn($a) => $a['passed']);
    $s['doing'] = isset($open[(int)$s['id']]);
}
unset($s);

/* CSV */
if (input('export') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ket-qua-' . $lid . '-' . date('Ymd') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Học sinh', 'Email', 'Số lượt', 'Điểm cao nhất (%)', 'Điểm lần cuối (%)', 'Kết quả', 'Nộp lần cuối']);
    foreach ($students as $s) fputcsv($out, [$s['name'], $s['email'], $s['n'], $s['best'] ?? '', $s['last']['percent'] ?? '', $s['n'] ? ($s['passed'] ? 'Đạt' : 'Chưa đạt') : 'Chưa làm', $s['last'] ? vn_date($s['last']['submitted_at'], true) : '']);
    exit;
}

$taken = array_filter($students, fn($s) => $s['n'] > 0);
$passN = count(array_filter($students, fn($s) => $s['passed']));
$avg = $taken ? (int)round(array_sum(array_column($taken, 'best')) / count($taken)) : 0;
$bins = ['0–49%' => 0, '50–69%' => 0, '70–84%' => 0, '85–100%' => 0];
foreach ($taken as $s) { $b = $s['best']; $bins[$b < 50 ? '0–49%' : ($b < 70 ? '50–69%' : ($b < 85 ? '70–84%' : '85–100%'))]++; }
$maxBin = max(1, max($bins));

/* Phân tích từng câu (dựa trên lượt làm tốt nhất của mỗi học sinh) */
$qs = quiz_questions($lid);
$stat = [];
foreach ($qs as $q) $stat[$q['id']] = ['q' => $q, 'n' => 0, 'ok' => 0, 'blank' => 0, 'picks' => [], 'samples' => []];
$review = 0;
foreach ($taken as $s) {
    $ans = json_decode((string)$s['best_att']['answers'], true) ?: [];
    $mk = json_decode((string)$s['best_att']['marks'], true) ?: [];
    if ($s['best_att']['needs_review']) $review++;
    foreach (json_decode($s['best_att']['layout'], true) ?: [] as $it) {
        if (!isset($stat[$it['q']])) continue;
        $g = $ans[$it['q']] ?? null;
        $stat[$it['q']]['n']++;
        if ($g === null || $g === '' || $g === []) $stat[$it['q']]['blank']++;
        elseif (question_fraction($stat[$it['q']]['q'], $g, $mk[$it['q']] ?? null) >= 0.5 && ($stat[$it['q']]['q']['type'] === 'essay' || question_fraction($stat[$it['q']]['q'], $g) >= 0.999)) $stat[$it['q']]['ok']++;
        else {
            if (is_array($g)) $g = implode(',', array_map(fn($x) => chr(65 + (int)$x), $g));
            elseif (in_array($stat[$it['q']]['q']['type'], ['single', 'truefalse'], true)) $g = chr(65 + (int)$g);
            elseif ($stat[$it['q']]['q']['type'] === 'essay') { if (count($stat[$it['q']]['samples']) < 2) $stat[$it['q']]['samples'][] = mb_substr((string)$g, 0, 400); $g = 'bài viết'; }
            else $g = mb_substr((string)$g, 0, 30);
            $stat[$it['q']]['picks'][$g] = ($stat[$it['q']]['picks'][$g] ?? 0) + 1;
        }
    }
}
$stat = array_values(array_filter($stat, fn($x) => $x['n'] > 0));
usort($stat, fn($a, $b) => ($a['ok'] / $a['n']) <=> ($b['ok'] / $b['n']));

/* AI phân tích kết quả cả lớp */
if (is_post() && input('action') === 'ai_analyze') {
    verify_csrf();
    if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
    if (!$taken) json_out(['ok' => false, 'error' => 'Chưa có học sinh nào làm bài để phân tích.']);
    $brief = 'Bài kiểm tra: ' . $l['title'] . ' (' . $l['course_title'] . ")\nSố học sinh: " . count($students) . ', đã làm: ' . count($taken) . ', đạt: ' . $passN . ', điểm TB: ' . $avg . '% (điểm đạt ' . $set['pass_percent'] . "%)\n\nTỉ lệ đúng từng câu (từ khó đến dễ):\n";
    foreach ($stat as $i => $x) {
        $brief .= ($i + 1) . '. [' . round($x['ok'] * 100 / $x['n']) . '% đúng, ' . ($x['q']['topic'] ?: 'không chủ đề') . ', ' . difficulty_label($x['q']['difficulty']) . '] ' . mb_strimwidth(ai_question_brief($x['q']), 0, 600, '…');
        if ($x['picks']) { arsort($x['picks']); $brief .= 'Học sinh hay chọn sai: ' . implode(', ', array_map(fn($k, $v) => "$k ($v em)", array_keys($x['picks']), $x['picks'])) . "\n"; }
        foreach ($x['samples'] as $smp) $brief .= 'Trích bài viết điểm thấp: ' . $smp . "\n";
        $brief .= "\n";
    }
    $weak = array_filter($students, fn($s) => $s['n'] && !$s['passed']);
    $brief .= 'Học sinh chưa đạt: ' . (implode(', ', array_map(fn($s) => $s['name'] . ' (' . $s['best'] . '%)', $weak)) ?: 'không có') . "\n";
    $brief .= 'Học sinh chưa làm: ' . count(array_filter($students, fn($s) => !$s['n'])) . " em\n";
    $key = 'analyze:' . $lid . ':' . $classId . ':' . md5($brief);
    try {
        $text = ai_cache_get($key);
        if ($text === null) {
            $sys = ai_base_rules() . "\nBạn là chuyên gia sư phạm, hỗ trợ giáo viên phân tích kết quả bài kiểm tra của lớp. Viết ngắn gọn, thực tế, có thể làm ngay. Gồm các phần:\n"
                . "## Tổng quan (2–3 câu)\n## Lỗ hổng kiến thức (theo chủ đề, nêu nguyên nhân sai phổ biến dựa trên phương án học sinh hay chọn)\n## Gợi ý giảng lại (2–4 hoạt động cụ thể cho buổi tới)\n## Học sinh cần hỗ trợ (nêu tên, việc nên làm)\nTối đa 300 chữ.";
            $r = ai_call('class_analysis', $sys, [['role' => 'user', 'text' => $brief]], ['temperature' => 0.4, 'max_tokens' => 2500]);
            $text = $r['text'];
            ai_cache_put($key, $text);
        }
        json_out(['ok' => true, 'html' => ai_render($text)]);
    } catch (RuntimeException $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
}

app_start('Kết quả · ' . $l['title'], 't_courses');
page_head($l['title'], e($l['course_title']) . ' · ' . count($qs) . ' câu · đạt từ ' . (int)$set['pass_percent'] . '%' . ($set['time_limit_min'] ? ' · ' . (int)$set['time_limit_min'] . ' phút' : ''),
    '<a class="btn btn-ghost" href="' . e(url('lesson', ['id' => $lid])) . '">' . icon('eye') . 'Xem bài</a><a class="btn btn-outline" href="' . e(url('t_lesson', ['id' => $lid])) . '">' . icon('edit') . 'Sửa</a><a class="btn btn-primary" href="' . e(url('t_results', array_filter(['lesson' => $lid, 'class' => $classId, 'export' => 1]))) . '">' . icon('download') . 'Xuất Excel</a>',
    crumbs(['Khóa học' => url('t_courses'), $l['course_title'] => url('t_course', ['id' => $courseId]), 'Kết quả bài kiểm tra' => null]));
?>
<?php if (count($classes) > 1): ?>
  <div class="tabs">
    <a class="tab<?= !$classId ? ' active' : '' ?>" href="<?= e(url('t_results', ['lesson' => $lid])) ?>">Tất cả lớp</a>
    <?php foreach ($classes as $c): ?><a class="tab<?= $classId === (int)$c['id'] ? ' active' : '' ?>" href="<?= e(url('t_results', ['lesson' => $lid, 'class' => $c['id']])) ?>"><?= e($c['name']) ?></a><?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Đã làm bài</div><div class="stat-value"><span data-count="<?= count($taken) ?>">0</span><small>/<?= count($students) ?></small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Đạt yêu cầu</div><div class="stat-value"><span data-count="<?= $passN ?>">0</span><small> · <?= $taken ? (int)round($passN * 100 / count($taken)) : 0 ?>%</small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('target') ?></span><div><div class="stat-label">Điểm trung bình</div><div class="stat-value"><span data-count="<?= $avg ?>" data-suffix="%">0</span></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('alert') ?></span><div><div class="stat-label">Chưa làm</div><div class="stat-value" data-count="<?= count($students) - count($taken) ?>">0</div></div></div>
</div>

<div class="grid g-main mt-3">
  <section class="card" data-anim>
    <div class="card-head"><h2>Điểm của học sinh</h2><div class="search-box" style="max-width:240px"><?= icon('search') ?><input type="search" placeholder="Tìm học sinh…" data-filter="rs-table" aria-label="Tìm học sinh"></div></div>
    <?php if (!$students): ?><?= empty_state('users', 'Chưa có học sinh', 'Khóa học chưa được giao cho lớp nào có học sinh.') ?><?php else: ?>
    <div class="table-wrap"><table class="table" id="rs-table">
      <thead><tr><th>Học sinh</th><th>Điểm cao nhất</th><th>Lượt</th><th>Kết quả</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($students as $s): ?>
        <tr data-search="<?= e($s['name'] . ' ' . $s['email']) ?>">
          <td><span class="person"><?= avatar($s) ?><span><b><?= e($s['name']) ?></b><small><?= e($s['email']) ?></small></span></span></td>
          <td><?php if ($s['best'] !== null): ?><div class="row" style="flex-wrap:nowrap;gap:8px;min-width:140px"><div class="grow"><?= progress_bar($s['best'], $s['passed'] ? 'done' : 'warn') ?></div><b class="small"><?= $s['best'] ?>%</b></div><?php else: ?><span class="muted small">—</span><?php endif; ?></td>
          <td class="small"><?= $s['n'] ?><?= $set['max_attempts'] ? '/' . (int)$set['max_attempts'] : '' ?></td>
          <td><?= $s['best_att'] && $s['best_att']['needs_review'] ? '<span class="badge b-amber">' . icon('pen') . 'Chờ chấm</span> ' : '' ?><?= $s['doing'] ? '<span class="badge b-blue b-dot">Đang làm</span>' : ($s['n'] ? ($s['passed'] ? '<span class="badge b-green">' . icon('check') . 'Đạt</span>' : '<span class="badge b-red">Chưa đạt</span>') : '<span class="badge">Chưa làm</span>') ?><?php if ($s['last']): ?><small class="muted" style="display:block;margin-top:4px;font-size:12px"><?= e(time_ago($s['last']['submitted_at'])) ?></small><?php endif; ?></td>
          <td class="text-right nowrap">
            <?php if ($s['best_att']): ?><a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('quiz', ['attempt' => $s['best_att']['id']])) ?>" aria-label="Xem bài làm" title="Xem bài làm tốt nhất"><?= icon('eye') ?></a><?php endif; ?>
            <?php if ($s['n']): ?><form method="post" style="display:inline" data-confirm="Xóa toàn bộ <?= $s['n'] ?> lượt làm của <?= e($s['name']) ?> để em làm lại từ đầu?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Cho làm lại" title="Cho làm lại từ đầu"><?= icon('rotate') ?></button></form><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>

  <aside class="stack">
    <section class="card ai-card" data-anim data-ai-box>
      <div class="ai-card-head">
        <span class="ai-orb"><?= icon('sparkle') ?></span>
        <div class="grow"><b>AI phân tích lớp</b><span class="small muted"><?= ai_ready() ? 'Lỗ hổng kiến thức, gợi ý giảng lại, em cần kèm thêm.' : e(ai_off_message($u)) ?></span></div>
      </div>
      <?php if (ai_ready()): ?><div style="padding:0 18px 16px"><button type="button" class="btn btn-ai btn-block" data-ai-action="ai_analyze" data-ai-url="<?= e($self) ?>"><?= icon('sparkle') ?>Phân tích kết quả</button></div><?php endif; ?>
      <div class="ai-out" data-ai-out hidden></div>
    </section>
    <?php if ($review): ?><div class="alert alert-info" data-anim><?= icon('pen') ?><span><b><?= $review ?> bài</b> có câu tự luận chờ chấm. Bấm "Xem bài" để chấm.</span></div><?php endif; ?>
    <section class="card card-pad" data-anim>
      <h2 class="card-title">Phổ điểm</h2>
      <div class="bars mt-2">
        <?php foreach ($bins as $k => $v): ?>
          <div class="bar-row"><span class="small"><?= $k ?></span><div class="bar-track"><span style="--w:<?= round($v * 100 / $maxBin) ?>%" class="<?= str_starts_with($k, '0') ? 'r' : (str_starts_with($k, '5') ? 'a' : 'g') ?>"></span></div><b class="small"><?= $v ?></b></div>
        <?php endforeach; ?>
      </div>
    </section>
    <section class="card" data-anim>
      <div class="card-head"><h2>Câu hỏi khó nhất</h2></div>
      <?php if (!$stat): ?><div class="card-body muted small">Chưa có dữ liệu.</div><?php endif; ?>
      <div class="list">
        <?php foreach (array_slice($stat, 0, 6) as $x): $r = (int)round($x['ok'] * 100 / $x['n']); ?>
          <div class="list-item" style="align-items:flex-start">
            <span class="qrate <?= $r < 50 ? 'r' : ($r < 75 ? 'a' : 'g') ?>"><?= $r ?>%</span>
            <span class="meta"><b style="font-weight:500;white-space:normal"><?= e(mb_strimwidth($x['q']['content'], 0, 110, '…')) ?></b><small><?= $x['ok'] ?>/<?= $x['n'] ?> em làm đúng<?= $x['blank'] ? ' · ' . $x['blank'] . ' bỏ trống' : '' ?><?= $x['q']['topic'] ? ' · ' . e($x['q']['topic']) : '' ?></small></span>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if ($stat): ?><div class="card-body small muted" style="border-top:1px solid var(--line-2)">Tỉ lệ làm đúng tính trên lượt tốt nhất của mỗi học sinh. Câu dưới 50% nên được giảng lại.</div><?php endif; ?>
    </section>
  </aside>
</div>
<?php app_end();
