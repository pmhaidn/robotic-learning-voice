<?php
/** Giảng viên / quản trị: Phiếu tự đánh giá (Phiếu A) – mở đợt, theo dõi lớp, cảnh báo thích ứng, xuất dữ liệu nghiên cứu */
$u = require_role('teacher', 'admin');
if (!sv_on()) { render_error(404, 'Chức năng này chưa được bật.'); exit; }
$classes = care_classes($u);
$classId = input_int('class');
if ($classId && !isset($classes[$classId]) && $classId !== -1) $classId = 0;

/**
 * Phạm vi sinh viên: lớp được chọn; hoặc "Tất cả" = sinh viên trong các lớp + sinh viên tự học (chưa vào lớp)
 * đã ghi danh học phần của giảng viên (quản trị: mọi sinh viên). class = -1: chỉ sinh viên chưa vào lớp.
 */
$scope_ids = function () use ($u, $classes, $classId): array {
    $ids = [];
    if ($classId > 0) $cids = [$classId];
    else $cids = $classId === -1 ? [] : array_keys($classes);
    if ($cids) foreach (rows('SELECT DISTINCT student_id FROM class_students WHERE class_id IN (' . in_list($cids) . ')', $cids) as $r) $ids[(int)$r['student_id']] = true;
    if ($classId <= 0) {
        $free = $u['role'] === 'admin'
            ? rows("SELECT u.id FROM users u WHERE u.role = 'student' AND u.status = 'active' AND (EXISTS (SELECT 1 FROM survey_responses r WHERE r.user_id = u.id AND r.form = 'A') OR EXISTS (SELECT 1 FROM enrollments e WHERE e.user_id = u.id))")
            : rows("SELECT DISTINCT e.user_id AS id FROM enrollments e JOIN courses c ON c.id = e.course_id JOIN users u ON u.id = e.user_id AND u.status = 'active' AND u.role = 'student' WHERE c.teacher_id = ?", [$u['id']]);
        foreach ($free as $r) if ($classId === 0 || !val('SELECT 1 FROM class_students WHERE student_id = ? LIMIT 1', [(int)$r['id']])) $ids[(int)$r['id']] = true;
    }
    return array_keys($ids);
};

if (is_post() && input('action') === 'waves') {
    verify_csrf();
    $w = array_values(array_intersect(array_keys(SV_WAVES), (array)($_POST['waves'] ?? [])));
    set_setting('survey_waves', implode(',', $w));
    if ($w && isset($_POST['notify'])) {
        // Báo sinh viên các lớp (thông báo chuông + email) đợt vừa mở
        $sids = $scope_ids();
        $names = implode(', ', array_map(fn($x) => SV_WAVES[$x][0], $w));
        foreach ($sids as $sid) {
            notify([$sid], 'Mời bạn làm Phiếu tự đánh giá', $names . ' đang mở. Khoảng 10–15 phút, không ảnh hưởng điểm.', url('survey'), 'info');
            mail_user($sid, 'Mời bạn làm Phiếu tự đánh giá', 'Phiếu tự đánh giá đang mở', '<p>' . e($names) . ' đang mở. Phiếu giúp hệ thống hiểu cách học của bạn để đưa ra gợi ý và cảnh báo phù hợp. Khoảng 10–15 phút, không có đúng sai và không ảnh hưởng điểm học phần.</p>', 'Làm phiếu', url('survey'));
        }
        flash('success', 'Đã mở ' . $names . ' và gửi lời mời tới ' . count($sids) . ' sinh viên.');
    } else flash('success', $w ? 'Đã cập nhật các đợt đang mở.' : 'Đã đóng tất cả các đợt.');
    redirect(url('t_survey', array_filter(['class' => $classId])));
}

// Sinh viên trong phạm vi
$scope = $scope_ids();
$students = $scope ? rows('SELECT id, name, email FROM users WHERE id IN (' . in_list($scope) . ') ORDER BY name', $scope) : [];
$sids = array_map('intval', array_column($students, 'id'));
// Lớp của từng sinh viên (để hiện cột Lớp và ghi vào tệp xuất)
$cls = [];
if ($sids) foreach (rows('SELECT cs.student_id, c.name FROM class_students cs JOIN classes c ON c.id = cs.class_id WHERE cs.student_id IN (' . in_list($sids) . ') ORDER BY c.id', $sids) as $r) $cls[(int)$r['student_id']] ??= $r['name'];
$resp = [];
if ($sids) foreach (rows("SELECT user_id, wave, submitted_at, consent FROM survey_responses WHERE form = 'A' AND user_id IN (" . in_list($sids) . ')', $sids) as $r) $resp[(int)$r['user_id']][$r['wave']] = $r;

// Xuất dữ liệu nghiên cứu (Excel)
if (input('export') === '1') {
    require_once ROOT . '/app/xlsx.php';
    $def = sv_def();
    $bgCodes = array_map(fn($q) => 'bg' . $q['n'], $def['bg']);
    $itemCodes = array_column($def['items'], 'code');
    $openCodes = ['open1', 'open2', 'open3'];
    $head = array_merge(['Mã NC', 'Lớp', 'Đợt', 'Thời điểm nộp', 'Đồng ý liên kết dữ liệu'], array_map(fn($c) => 'I.' . substr($c, 2), $bgCodes), $itemCodes, ['III.1', 'III.2', 'III.3']);
    $raw = [array_map(fn($h) => ['v' => $h, 's' => 'head'], $head)];
    $rowsDb = $sids ? rows("SELECT * FROM survey_responses WHERE form = 'A' AND submitted_at IS NOT NULL AND user_id IN (" . in_list($sids) . ') ORDER BY user_id, wave', $sids) : [];
    $consent = [];
    foreach ($rowsDb as $r) if ($r['consent'] !== null) $consent[(int)$r['user_id']] = (int)$r['consent'];
    foreach ($rowsDb as $r) {
        $a = json_decode((string)$r['answers'], true) ?: [];
        $line = [sv_code((int)$r['user_id']), $cls[(int)$r['user_id']] ?? 'Chưa vào lớp', $r['wave'], $r['submitted_at'], isset($consent[(int)$r['user_id']]) ? ($consent[(int)$r['user_id']] ? 'Đồng ý' : 'Không đồng ý') : ''];
        foreach (array_merge($bgCodes, $itemCodes, $openCodes) as $c) {
            $v = $a[$c] ?? null;
            $line[] = $v === null ? null : ($v === 0 && !str_starts_with($c, 'bg') ? 'KAD' : (is_int($v) ? $v : (string)$v));
        }
        $raw[] = $line;
    }
    // Điểm thang đo theo sinh viên; dữ liệu hệ thống (10 hành vi) chỉ ghép với sinh viên đồng ý
    $cons = array_keys(SV_CONSTRUCTS);
    $sc = [array_map(fn($h) => ['v' => $h, 's' => 'head'], array_merge(['Mã NC', 'Lớp', 'Các đợt đã nộp'], $cons, ['Số cảnh báo cao', 'Số cảnh báo cần chú ý', 'Cảnh báo'], array_map(fn($b) => 'HV: ' . $b[1], BEHAVIORS)))];
    foreach ($students as $s) {
        $p = sv_profile((int)$s['id']);
        if (!$p) continue;
        $bh = !empty($consent[(int)$s['id']]) ? behavior_profile((int)$s['id']) : null;
        $line = [sv_code((int)$s['id']), $cls[(int)$s['id']] ?? 'Chưa vào lớp', implode(', ', array_keys($p['waves']))];
        foreach ($cons as $c) $line[] = isset($p['scores'][$c]) ? (float)$p['scores'][$c] : null;
        $line[] = count(array_filter($p['alerts'], fn($a) => $a['level'] === 'high'));
        $line[] = count(array_filter($p['alerts'], fn($a) => $a['level'] === 'mid'));
        $line[] = implode('; ', array_map(fn($a) => $a['title'], $p['alerts']));
        foreach (array_keys(BEHAVIORS) as $k) $line[] = $bh ? $bh[$k]['score'] : null;
        $sc[] = $line;
    }
    // Từ điển mã
    $dict = [[['v' => 'Mã', 's' => 'head'], ['v' => 'Phần', 's' => 'head'], ['v' => 'Thang đo', 's' => 'head'], ['v' => 'Nội dung', 's' => 'head'], ['v' => 'Thang trả lời', 's' => 'head'], ['v' => 'Đảo (R)', 's' => 'head'], ['v' => 'Có KAD', 's' => 'head']]];
    foreach ($def['bg'] as $q) $dict[] = ['I.' . $q['n'], 'Thông tin nền', '', $q['q'], $q['opts'] ? implode(' | ', array_map(fn($i, $o) => ($i + 1) . '=' . $o, array_keys($q['opts']), $q['opts'])) : 'Văn bản', '', ''];
    foreach ($def['items'] as $it) $dict[] = [$it['code'], $it['sec'], implode(', ', $it['cons']), $it['text'], $it['scale'] === 'abc' ? 'a=' . $it['opts'][0] . ' | b=' . $it['opts'][1] . ' | c=' . $it['opts'][2] : '1–5: ' . implode(' / ', SV_SCALES[$it['scale']]), $it['rev'] ? 'R' : '', $it['na'] ? 'KAD' : ''];
    foreach ($def['open'] as $i => $q) $dict[] = ['III.' . ($i + 1), 'Câu hỏi mở', '', $q, 'Văn bản', '', ''];
    $cw = array_fill(0, count($head), 9); $cw[0] = 13; $cw[1] = 24; $cw[3] = 18;
    xlsx_download('PhieuA-du-lieu-' . date('Ymd') . '.xlsx', [
        ['name' => 'Dữ liệu thô', 'rows' => $raw, 'freeze' => 1, 'freeze_cols' => 1, 'widths' => $cw],
        ['name' => 'Điểm thang đo', 'rows' => $sc, 'freeze' => 1, 'freeze_cols' => 1, 'widths' => array_merge([13, 24, 14], array_fill(0, count($cons), 8), [8, 8, 60], array_fill(0, 10, 10))],
        ['name' => 'Từ điển mã', 'rows' => $dict, 'freeze' => 1, 'widths' => [9, 13, 14, 80, 60, 8, 8]],
    ]);
    exit;
}

// Hồ sơ từng sinh viên (đã nộp ít nhất một đợt)
$profiles = [];
foreach ($students as $s) if (isset($resp[(int)$s['id']])) $profiles[(int)$s['id']] = sv_profile((int)$s['id']);
$profiles = array_filter($profiles);
$avg = [];
foreach ($profiles as $p) foreach ($p['scores'] as $k => $v) $avg[$k][] = $v;
$avg = array_map(fn($vs) => round(array_sum($vs) / count($vs), 2), $avg);
$alertCount = [];
foreach ($profiles as $p) foreach ($p['alerts'] as $a) if ($a['level'] !== 'info') $alertCount[$a['title']] = ($alertCount[$a['title']] ?? 0) + 1;
arsort($alertCount);
$done = fn(string $w) => count(array_filter($resp, fn($r) => !empty($r[$w]['submitted_at'])));
$open = sv_open_waves();
$self = fn(array $x = []) => url('t_survey', array_filter(['class' => $classId] + $x));

app_start('Phiếu tự đánh giá', 't_survey');
page_head('Phiếu tự đánh giá (Phiếu A)', 'Sinh viên tự đánh giá đặc điểm học tập qua 3 đợt; hệ thống chấm thang đo, đối chiếu với dữ liệu học tập và đưa ra cảnh báo thích ứng.',
    '<form method="get" action="' . e(url('t_survey')) . '" class="row"><select class="select-sm" name="class" onchange="this.form.submit()" aria-label="Chọn lớp"><option value="0">' . ($u['role'] === 'admin' ? 'Tất cả lớp' : 'Tất cả lớp của tôi') . '</option>'
    . implode('', array_map(fn($id, $n) => '<option value="' . $id . '"' . ($id === $classId ? ' selected' : '') . '>' . e($n) . '</option>', array_keys($classes), $classes))
    . '<option value="-1"' . ($classId === -1 ? ' selected' : '') . '>Sinh viên chưa vào lớp</option></select></form>'
    . '<a class="btn btn-outline" href="' . e($self(['export' => 1])) . '">' . icon('download') . 'Xuất dữ liệu nghiên cứu</a>');
?>
<div class="grid g-4" data-anim>
  <div class="card stat"><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Sinh viên</div><div class="stat-value"><?= count($students) ?></div></div></div>
  <?php foreach (SV_WAVES as $w => [$wn]): ?><div class="card stat"><span class="stat-ic <?= $done($w) ? 'green' : 'amber' ?>"><?= icon('clipboard') ?></span><div><div class="stat-label"><?= e($wn) ?></div><div class="stat-value"><?= $done($w) ?><small class="muted" style="font-size:15px;font-weight:600">/<?= count($students) ?></small></div></div></div><?php endforeach; ?>
</div>

<form method="post" class="card card-pad mt-3 sv-ctl" action="<?= e($self()) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="waves">
  <b><?= icon('calendar') ?> Đợt đang mở cho sinh viên</b>
  <div class="sv-chips"><?php foreach (SV_WAVES as $w => [$wn]): ?><label><input type="checkbox" name="waves[]" value="<?= $w ?>"<?= in_array($w, $open, true) ? ' checked' : '' ?>><span><?= e($wn) ?></span></label><?php endforeach; ?></div>
  <label class="small"><input type="checkbox" name="notify" value="1"> Gửi lời mời (thông báo + email) tới sinh viên <?= $classId > 0 ? 'lớp này' : ($classId === -1 ? 'chưa vào lớp' : 'trong danh sách bên dưới') ?></label>
  <button class="btn btn-primary btn-sm"><?= icon('check') ?>Lưu</button>
</form>

<?php if ($profiles): ?>
<div class="grid g-main mt-3" style="grid-template-columns:minmax(0,1fr) minmax(0,1fr)">
  <section class="card card-pad"><h2 class="card-title"><?= icon('chart') ?> Điểm trung bình thang đo của lớp</h2><p class="small muted" style="margin:6px 0 14px;line-height:1.5"><?= count($profiles) ?> sinh viên đã nộp ít nhất một đợt · thang 1–5</p><?= sv_scores_html($avg) ?></section>
  <section class="card card-pad"><h2 class="card-title"><?= icon('alert') ?> Cảnh báo phổ biến</h2>
    <?php if ($alertCount): ?><table class="sv-sc"><?php foreach (array_slice($alertCount, 0, 10, true) as $t => $n): ?><tr><td><?= e($t) ?></td><td><span class="sv-bar sv-warn"><i style="width:<?= (int)round($n * 100 / max(1, count($profiles))) ?>%"></i></span> <b><?= $n ?></b> <small class="muted">sinh viên</small></td></tr><?php endforeach; ?></table>
    <?php else: ?><p class="muted small">Chưa có cảnh báo.</p><?php endif; ?>
  </section>
</div>
<?php endif; ?>

<section class="card mt-3">
  <div class="card-pad row-between" style="padding-bottom:0;gap:12px;flex-wrap:wrap"><h2 class="card-title">Từng sinh viên <small class="muted" style="font-weight:500">(<?= count($students) ?>)</small></h2>
    <div class="search-box"><?= icon('search') ?><input type="search" placeholder="Tìm tên, email, lớp, cảnh báo…" data-filter="sv-table" aria-label="Tìm sinh viên"></div></div>
  <div class="table-wrap"><table class="table" id="sv-table">
    <thead><tr><th>Sinh viên</th><th>Lớp</th><?php foreach (SV_WAVES as $w => $x): [$wShort, $wWhen] = array_pad(explode(' · ', $x[0], 2), 2, ''); ?><th class="c" title="<?= e($x[0]) ?>" style="white-space:nowrap;line-height:1.25"><?= e($wShort) ?><br><small class="muted" style="font-weight:500"><?= e(str_replace(' học phần', '', $wWhen)) ?></small></th><?php endforeach; ?><th>Cảnh báo thích ứng</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($students as $s): $sid = (int)$s['id']; $p = $profiles[$sid] ?? null; $hi = $p ? array_values(array_filter($p['alerts'], fn($a) => $a['level'] !== 'info')) : []; ?>
      <tr data-search="<?= e($s['name'] . ' ' . $s['email'] . ' ' . ($cls[$sid] ?? 'Chưa vào lớp') . ' ' . (!$p ? 'Chưa làm phiếu' : 'Đã nộp ' . ($hi ? 'Có cảnh báo ' . implode(' ', array_column($hi, 'title')) : 'Không có cảnh báo'))) ?>">
        <td><b><?= e($s['name']) ?></b><br><small class="muted"><?= e($s['email']) ?></small></td>
        <td class="small" style="min-width:180px"><?= isset($cls[$sid]) ? e($cls[$sid]) : '<span class="muted">Chưa vào lớp</span>' ?></td>
        <?php foreach (SV_WAVES as $w => $x): $r = $resp[$sid][$w] ?? null; ?><td class="c"><?= $r && $r['submitted_at'] ? '<span class="g" title="' . e(date('H:i d/m/Y', strtotime($r['submitted_at']))) . '">✓</span>' : ($r ? '<small class="muted">nháp</small>' : '<span class="muted">—</span>') ?></td><?php endforeach; ?>
        <td><?php if (!$p): ?><span class="muted small">Chưa làm phiếu</span><?php elseif (!$hi): ?><span class="small g">Không có cảnh báo</span><?php else: ?>
          <?php foreach (array_slice($hi, 0, 3) as $a): ?><span class="badge <?= $a['level'] === 'high' ? 'b-red' : 'b-amber' ?>" style="margin:2px 4px 2px 0" title="<?= e($a['gv']) ?>"><?= e($a['title']) ?></span><?php endforeach; ?><?= count($hi) > 3 ? '<small class="muted">+' . (count($hi) - 3) . '</small>' : '' ?>
        <?php endif; ?></td>
        <td><a class="btn btn-sm btn-ghost" href="<?= e(url('learner', ['id' => $sid])) ?>#phieuA"><?= icon('layers') ?>Hồ sơ</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$students): ?><tr><td colspan="7" class="muted">Chưa có sinh viên nào trong phạm vi này.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>
<p class="small muted mt-3"><?= icon('shield') ?> Tệp xuất dùng <b>mã nghiên cứu</b> (bí danh) thay cho họ tên. Điểm 10 hành vi do hệ thống ghi nhận chỉ được ghép cho sinh viên chọn “Đồng ý” ở câu 14 Phần I. Giá trị KAD = Không áp dụng.</p>
<?php app_end();
