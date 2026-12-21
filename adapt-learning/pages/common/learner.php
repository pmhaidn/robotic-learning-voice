<?php
/**
 * Hồ sơ người học (mô hình người học động 6 chiều) và vòng lặp dạy học thích ứng:
 * dữ liệu → mô hình → phân tích → nhu cầu → phương án (hệ thống đề xuất, giáo viên chọn & điều chỉnh) → theo dõi → đánh giá.
 * Học sinh xem của mình; giáo viên xem học sinh lớp mình; phụ huynh xem con; quản trị xem tất cả.
 */
$u = require_login();
$role = $u['role'];
$sid = $role === 'student' ? (int)$u['id'] : input_int('id');
$self = $role === 'student' ? url('learner') : url('learner', ['id' => $sid]);
$isStaff = in_array($role, ['teacher', 'admin'], true);

if (is_post()) {
    verify_csrf();
    $act = input('action');
    try {
        if ($act === 'checkin') {
            if ($role !== 'student') throw new InvalidArgumentException('Chỉ học sinh gửi cảm nhận.');
            checkin_save((int)$u['id'], input('source'), input_int('ref'), input_int('mood'), input_int('difficulty') ?: null, input('note'));
            if (is_ajax()) json_out(['ok' => true]);
            flash('success', 'Cảm ơn em đã chia sẻ cảm nhận.');
            back($self);
        }
        if (!$sid || !learner_can_view($u, $sid)) throw new InvalidArgumentException('Bạn không xem được hồ sơ học sinh này.');
        if ($act === 'profile' && $role === 'student') {
            learner_profile_save($sid, $_POST);
            flash('success', 'Đã lưu phiếu thông tin. Hệ thống sẽ dùng để gợi ý bài vừa sức hơn.');
            redirect($self . '#survey');
        }
        if ($act === 'ai') {
            $model = learner_model($sid);
            json_out(['ok' => true, 'html' => ai_render(learner_ai($model, learner_needs($sid, $model), $role, $u))]);
        }
        if ($act === 'assign' && $isStaff) {
            $cls = learner_teacher_class($u, $sid);
            adapt_assign($u, $sid, $cls ? (int)$cls['id'] : null, $_POST);
            flash('success', 'Đã giao phương án và gửi thông báo cho học sinh' . (input('to_parent') ? ' và phụ huynh' : '') . '.');
            redirect($self . '#adapt');
        }
        if ($act === 'close' && $isStaff) {
            q("UPDATE adapt_actions SET status = 'closed' WHERE id = ? AND student_id = ? AND status = 'open'" . ($role === 'admin' ? '' : ' AND teacher_id = ' . (int)$u['id']), [input_int('aid'), $sid]);
            flash('success', 'Đã kết thúc phương án.');
            redirect($self . '#adapt');
        }
        if ($act === 'done' && $role === 'student') {
            q("UPDATE adapt_actions SET status = 'done', done_at = NOW() WHERE id = ? AND student_id = ? AND status = 'open'", [input_int('aid'), $sid]);
            flash('success', 'Tuyệt! Thầy cô sẽ thấy em đã hoàn thành.');
            redirect($self . '#adapt');
        }
        throw new InvalidArgumentException('Thao tác không hợp lệ.');
    } catch (InvalidArgumentException | RuntimeException $ex) {
        if (is_ajax()) json_out(['ok' => false, 'error' => $ex->getMessage()], 400);
        flash('error', $ex->getMessage());
        redirect($self);
    }
}

if (!$sid || !learner_can_view($u, $sid) || val('SELECT role FROM users WHERE id = ?', [$sid]) !== 'student') {
    http_response_code(404);
    render_error(404, 'Không tìm thấy hồ sơ người học hoặc bạn không có quyền xem.');
    return;
}

adapt_refresh($sid);
$model = learner_model($sid);
$dims = $model['dims'];
$st = $model['student'];
$needs = learner_needs($sid, $model);
$actions = adapt_list($sid, 30);
$cycle = learner_cycle($model, $needs, $actions);
$pf = $model['raw']['profile'];
$cls = $isStaff ? learner_teacher_class($u, $sid) : null;
$openKeys = [];
foreach ($actions as $a) if ($a['status'] === 'open') $openKeys[$a['need'] . '|' . $a['branch']] = true;
$name = $role === 'student' ? 'em' : first_name((string)$st['name']);
$measured = array_filter($dims, fn($d) => $d['score'] !== null);
$overall = $measured ? (int)round(array_sum(array_column($measured, 'score')) / count($measured)) : null;

$crumbs = match ($role) {
    'teacher', 'admin' => crumbs(($cls ? [$cls['name'] => url('t_class', ['id' => $cls['id']]) . '#mastery'] : []) + [$st['name'] => null]),
    'parent' => crumbs(['Con của tôi' => url('p_children'), $st['name'] => url('p_child', ['id' => $sid]), 'Hồ sơ người học' => null]),
    default => '',
};
app_start('Hồ sơ người học' . ($role === 'student' ? '' : ' · ' . $st['name']), $role === 'student' ? 'learner' : ($role === 'parent' ? 'p_children' : ($role === 'admin' ? 'a_users' : 't_classes')));
page_head($role === 'student' ? 'Hồ sơ người học của em' : 'Hồ sơ người học · ' . $st['name'],
    'Mô hình người học 6 chiều, cập nhật liên tục từ dữ liệu học tập · ' . e(($st['grade_name'] ?? 'Chưa chọn khối')) . ($st['last_login_at'] ? ' · Hoạt động ' . time_ago($st['last_login_at']) : ''),
    $role === 'student' ? '<a class="btn btn-outline" href="#survey">' . icon('edit') . 'Phiếu “Về em”</a><a class="btn btn-primary" href="#needs">' . icon('target') . 'Khuyến nghị cho em</a>'
        : ($isStaff ? '<a class="btn btn-outline" href="' . e(url('report', ['id' => $sid])) . '" target="_blank" rel="noopener">' . icon('download') . 'Xuất báo cáo</a><a class="btn btn-primary" href="#needs">' . icon('sliders') . 'Chọn phương án thích ứng</a>' : '<a class="btn btn-outline" href="' . e(url('report', ['id' => $sid])) . '" target="_blank" rel="noopener">' . icon('download') . 'Xuất báo cáo</a>'),
    $crumbs);
?>
<div class="lm-top">
  <section class="card lm-radar" data-anim>
    <div class="card-head"><div><h2 style="margin:0">Mô hình người học</h2><small class="muted">Điểm 0–100 của từng chiều · cập nhật sau mỗi câu làm, mỗi lần chia sẻ</small></div>
      <span class="pring" style="--p:<?= (int)($overall ?? 0) ?>"><b><?= $overall ?? '—' ?></b></span></div>
    <div class="lm-radar-body">
      <?= learner_radar($dims) ?>
      <ul class="lm-legend">
        <?php foreach ($dims as $k => $d): ?>
          <li><a href="#dim-<?= e($k) ?>"><span class="lm-dot <?= lm_tone($d['score']) ?>"><?= icon($d['icon']) ?></span><span><b><?= e($d['name']) ?></b><small><?= e($d['level']) ?></small></span></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
  <section class="card lm-cycle" data-anim>
    <div class="card-head"><div><h2 style="margin:0">Vòng lặp dạy học thích ứng</h2><small class="muted">7 bước, lặp liên tục để cải tiến</small></div></div>
    <ol class="cycle-list">
      <?php foreach ($cycle as $i => [$t, $v, $ic]): ?>
        <li class="cy-<?= $i < 3 ? 'a' : ($i < 5 ? 'b' : 'c') ?>"><span class="cy-n"><?= $i + 1 ?></span><span class="meta"><b><?= e($t) ?></b><small><?= e($v) ?></small></span><?= icon($ic) ?></li>
      <?php endforeach; ?>
    </ol>
    <p class="cycle-loop small muted"><?= icon('refresh') ?> Đánh giá xong, mô hình được cập nhật và bắt đầu chu kỳ mới</p>
  </section>
</div>

<h2 class="section-title mt-4">Sáu chiều của mô hình</h2>
<div class="grid g-3 lm-dims">
  <?php foreach ($dims as $k => $d): ?>
    <article class="card lm-dim" id="dim-<?= e($k) ?>" data-anim>
      <header><span class="lm-dot <?= lm_tone($d['score']) ?>"><?= icon($d['icon']) ?></span><div class="grow"><h3><?= e($d['name']) ?></h3><small class="muted"><?= e($d['level']) ?></small></div>
        <?php if ($d['score'] !== null): ?><b class="lm-score <?= lm_tone($d['score']) ?>"><?= $d['score'] ?></b><?php endif; ?></header>
      <p class="lm-sum"><?= e($d['summary']) ?></p>
      <?php if (!empty($d['bars'])): ?>
        <div class="lm-bars">
          <?php foreach ($d['bars'] as [$lbl, $v, $n]): ?>
            <div><span><?= e($lbl) ?></span><?= mastery_bar($v === null ? null : $v / 100) ?><b><?= $v === null ? '—' : $v . '%' ?></b></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if (!empty($d['affect']['days'])): $af = $d['affect']; ?>
        <div>
          <div class="af-strip"><?php foreach ($af['days'] as [$day, $st]): ?><span class="af-d<?= $st ? ' af-' . e(AFFECT_STATES[$st][2]) : '' ?>" title="<?= e(date('d/m', strtotime($day)) . ': ' . ($st ? AFFECT_STATES[$st][1] : 'không học')) ?>"><?= $st ? AFFECT_STATES[$st][0] : '' ?></span><?php endforeach; ?></div>
          <small class="muted af-cap">14 ngày gần đây · hệ thống tự nhận biết từ cách làm bài</small>
        </div>
        <?php if ($af['evidence']): ?><ul class="af-ev"><?php foreach (array_slice($af['evidence'], 0, 4) as [$k, $t]): ?><li class="af-<?= e(AFFECT_STATES[$k][2]) ?>"><?= e($t) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($d['moods'])): ?>
        <small class="muted">Em tự chia sẻ (30 ngày):</small>
        <div class="lm-moods"><?php foreach (LC_MOODS as $mk => [$emo, $lbl]): ?><span title="<?= e($lbl) ?>"><i><?= $emo ?></i><b><?= (int)$d['moods'][$mk] ?></b><small><?= e($lbl) ?></small></span><?php endforeach; ?></div>
      <?php endif; ?>
      <dl class="lm-facts">
        <?php foreach ($d['facts'] as [$fk, $fv]): ?><div><dt><?= e($fk) ?></dt><dd><?= e($fv) ?></dd></div><?php endforeach; ?>
      </dl>
      <?php if (!empty($d['outcomes'])): ?>
        <div class="lm-outcomes"><b class="small">Mức đạt chuẩn đầu ra theo khóa</b>
          <?php foreach ($d['outcomes'] as $o): ?>
            <div><span class="ellipsis"><?= e($o['title']) ?></span><?= mastery_bar($o['pct'] / 100) ?><small><?= $o['ok'] ?>/<?= $o['of'] ?></small></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</div>

<?php $bh = behavior_profile($sid); $bhAvg = behavior_avg($bh); ?>
<section class="card card-pad mt-4" id="behaviors" data-anim>
  <div class="row-between" style="margin-bottom:12px"><div><h2 class="card-title" style="margin:0"><?= icon('activity') ?> 10 hành vi học tập</h2><small class="muted">Hệ thống tự đo từ dữ liệu 30 ngày gần nhất · rê chuột vào từng ô để xem cách đo</small></div>
    <?php if ($bhAvg !== null): [$bl, $bt] = bh_level($bhAvg); ?><span class="badge <?= ['good' => 'b-green', 'ok' => 'b-blue', 'warn' => 'b-amber', 'bad' => 'b-red'][$bt] ?? '' ?>">Trung bình <?= $bhAvg ?>/100 · <?= e($bl) ?></span><?php endif; ?></div>
  <?= behavior_grid_html($bh) ?>
</section>

<?php if (sv_on() && in_array($role, ['student', 'teacher', 'admin'], true)): $sp = sv_profile($sid); ?>
<section class="card card-pad mt-4" id="phieuA" data-anim>
  <div class="row-between" style="margin-bottom:10px"><div><h2 class="card-title" style="margin:0"><?= icon('clipboard') ?> Phiếu tự đánh giá (Phiếu A)</h2>
    <small class="muted"><?= $sp ? 'Đã nộp: ' . e(implode(', ', array_map(fn($w, $t) => $w . ' (' . date('d/m', strtotime($t)) . ')', array_keys($sp['waves']), $sp['waves']))) : 'Chưa nộp đợt nào' ?></small></div>
    <a class="btn btn-sm btn-ghost" href="<?= e(url($role === 'student' ? 'survey' : 't_survey')) ?>"><?= icon('arrow-right') ?><?= $role === 'student' ? 'Làm phiếu' : 'Xem cả lớp' ?></a></div>
  <?php if ($sp): ?>
    <div class="grid g-main" style="grid-template-columns:minmax(0,1.1fr) minmax(0,1fr)">
      <div><h3 class="sv-h3">Cảnh báo thích ứng</h3><?= sv_alerts_html($sp['alerts'], $role === 'student' ? 'sv' : 'gv') ?></div>
      <div><h3 class="sv-h3">Điểm thang đo (1–5)</h3><?= sv_scores_html($sp['scores']) ?></div>
    </div>
  <?php else: ?><p class="muted small" style="margin:0"><?= $role === 'student' ? 'Bạn hãy làm phiếu ở đợt đang mở để hệ thống hiểu cách học của bạn hơn.' : 'Sinh viên chưa làm phiếu tự đánh giá.' ?></p><?php endif; ?>
</section>
<?php endif; ?>

<section class="mt-4" id="needs">
  <div class="sec-head">
    <div><h2 class="section-title" style="margin:0"><?= $role === 'student' ? 'Khuyến nghị học tập cho em' : 'Bộ máy ra quyết định thích ứng' ?></h2>
      <p class="muted small"><?= $isStaff ? 'Hệ thống phân tích mô hình, xác định nhu cầu và đề xuất phương án theo 3 nhánh. Thầy cô chọn, sửa lời nhắn rồi giao riêng cho ' . e($name) . '.'
          : ($role === 'student' ? 'Hệ thống đọc hồ sơ của em và gợi ý việc nên làm. Thầy cô cũng có thể giao riêng cho em.' : 'Những điều hệ thống nhận thấy và hướng hỗ trợ con.') ?></p></div>
    <div class="branch-legend"><?php foreach (ADAPT_BRANCHES as $bk => [$bl, $bi]): ?><span class="br br-<?= $bk ?>"><?= icon($bi) ?><?= e($bl) ?></span><?php endforeach; ?></div>
  </div>
  <?php if (!$needs): ?>
    <div class="card"><?= empty_state('check-circle', 'Chưa phát hiện nhu cầu cần can thiệp', 'Các chiều của mô hình đang ổn định. Hệ thống tiếp tục theo dõi sau mỗi hoạt động học tập.') ?></div>
  <?php else: ?>
    <div class="need-list">
      <?php foreach ($needs as $nd): ?>
        <article class="card need" data-anim>
          <div class="need-main">
            <span class="dim-tag"><?= icon($dims[$nd['dim']]['icon']) ?><?= e($dims[$nd['dim']]['name']) ?></span>
            <?php if ($nd['prio'] >= 3): ?><span class="badge b-red">Ưu tiên cao</span><?php elseif ($nd['prio'] === 2): ?><span class="badge b-amber">Nên xử lý</span><?php endif; ?>
            <h3><?= e($nd['title']) ?></h3>
            <p class="muted small"><?= e($nd['why']) ?></p>
          </div>
          <div class="need-opts">
            <?php foreach ($nd['options'] as $op): $given = isset($openKeys[$nd['code'] . '|' . $op['branch']]); ?>
              <div class="opt br-<?= e($op['branch']) ?>">
                <span class="br"><?= icon(ADAPT_BRANCHES[$op['branch']][1]) ?><?= e(ADAPT_BRANCHES[$op['branch']][0]) ?></span>
                <b><?= e($op['title']) ?></b>
                <?php if ($role === 'student'): ?>
                  <?php if ($op['url']): ?><a class="btn btn-sm btn-outline" href="<?= e($op['url']) ?>">Làm ngay<?= icon('arrow-right') ?></a><?php elseif ($op['message']): ?><small class="muted"><?= e($op['message']) ?></small><?php endif; ?>
                <?php elseif ($isStaff): ?>
                  <?php if ($given): ?><span class="badge b-green"><?= icon('check') ?>Đã giao</span>
                  <?php else: ?>
                    <details class="opt-edit"><summary class="btn btn-sm btn-outline"><?= icon('edit') ?>Chọn &amp; điều chỉnh</summary>
                      <form method="post" action="<?= e($self) ?>" class="stack-sm"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="assign">
                        <?php foreach (['branch', 'skill_id', 'lesson_id', 'target_n', 'url'] as $hk): ?><input type="hidden" name="<?= $hk ?>" value="<?= e((string)($op[$hk] ?? '')) ?>"><?php endforeach; ?>
                        <input type="hidden" name="need" value="<?= e($nd['code']) ?>">
                        <div class="field"><label>Tên phương án</label><input type="text" name="title" value="<?= e($op['title']) ?>" maxlength="200" required></div>
                        <div class="field"><label>Lời nhắn cho <?= e($name) ?></label><textarea name="message" rows="3" maxlength="600"><?= e($op['message']) ?></textarea></div>
                        <label class="check small"><input type="checkbox" name="to_parent" value="1"<?= $op['branch'] === 'support' && in_array($nd['code'], ['idle', 'hw', 'live_absent'], true) ? ' checked' : '' ?>> Gửi kèm cho phụ huynh</label>
                        <button class="btn btn-sm btn-primary" type="submit"><?= icon('send') ?>Giao cho <?= e($name) ?></button>
                      </form>
                    </details>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <?php if ($isStaff): ?>
    <details class="card custom-plan mt-2">
      <summary><?= icon('plus') ?><b>Tự thiết kế phương án khác</b><small class="muted">Thầy cô quyết định nội dung, nhiệm vụ hoặc cách hỗ trợ riêng</small></summary>
      <form method="post" action="<?= e($self) ?>" class="card-body grid g-2"><?= csrf_field() ?>
        <input type="hidden" name="action" value="assign"><input type="hidden" name="need" value="custom">
        <div class="field"><label>Nhánh</label><select name="branch"><?php foreach (ADAPT_BRANCHES as $bk => [$bl, , $bd]): ?><option value="<?= $bk ?>"><?= e($bl . ' — ' . $bd) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Tên phương án</label><input type="text" name="title" maxlength="200" required placeholder="VD: Kèm riêng 15 phút cuối giờ thứ Năm"></div>
        <div class="field" style="grid-column:1/-1"><label>Lời nhắn</label><textarea name="message" rows="3" maxlength="600"></textarea></div>
        <div class="row" style="grid-column:1/-1"><label class="check small"><input type="checkbox" name="to_parent" value="1"> Gửi kèm cho phụ huynh</label><button class="btn btn-primary btn-sm" type="submit"><?= icon('send') ?>Giao cho <?= e($name) ?></button></div>
      </form>
    </details>
  <?php endif; ?>
</section>

<section class="card ai-card mt-3" data-anim data-ai-box>
  <div class="ai-card-head">
    <span class="ai-orb"><?= icon('sparkle') ?></span>
    <div class="grow"><b>AI phân tích &amp; dự báo</b><span class="small muted"><?= ai_ready() ? 'Đọc cả 6 chiều, nêu mối liên hệ giữa chúng, dự báo 2–4 tuần tới và đề xuất ưu tiên.' : e(ai_off_message($u)) ?></span></div>
    <?php if (ai_ready()): ?><button type="button" class="btn btn-ai" data-ai-action="ai" data-ai-url="<?= e($self) ?>"><?= icon('sparkle') ?>Phân tích</button><?php endif; ?>
  </div>
  <div class="ai-out" data-ai-out hidden></div>
</section>

<div class="grid g-main mt-3">
  <section class="card" id="adapt" data-anim>
    <div class="card-head"><div><h2 style="margin:0"><?= $role === 'student' ? 'Thầy cô giao riêng cho em' : 'Nhật ký can thiệp & hiệu quả' ?></h2>
      <small class="muted">Theo dõi tiến độ và so sánh trước – sau mỗi phương án (vòng phản hồi sư phạm)</small></div></div>
    <?php if (!$actions): ?>
      <div class="card-body muted small"><?= $isStaff ? 'Chưa giao phương án nào. Chọn ở mục phía trên.' : 'Chưa có phương án nào được giao riêng.' ?></div>
    <?php else: ?>
      <div class="list adapt-list">
        <?php foreach ($actions as $a): ?>
          <div class="list-item adapt <?= e($a['status']) ?>">
            <span class="br br-<?= e($a['branch']) ?> ic-only" title="<?= e(ADAPT_BRANCHES[$a['branch']][0]) ?>"><?= icon(ADAPT_BRANCHES[$a['branch']][1]) ?></span>
            <span class="meta grow">
              <b><?= e($a['title']) ?></b>
              <small><?= e(ADAPT_BRANCHES[$a['branch']][0]) ?> · <?= e($a['teacher_name'] ?: 'Trung tâm') ?> · <?= e(time_ago($a['created_at'])) ?><?= $a['skill_name'] ? ' · ' . e($a['skill_name']) : '' ?></small>
              <?php if ($a['message']): ?><small class="adapt-msg"><?= e($a['message']) ?></small><?php endif; ?>
              <span class="adapt-stat">
                <?= $a['status'] === 'open' ? '<span class="badge b-blue">Đang thực hiện</span>' : ($a['status'] === 'done' ? '<span class="badge b-green">Hoàn thành</span>' : '<span class="badge b-ghost">Đã kết thúc</span>') ?>
                <?php if ($a['progress']): ?><span class="small"><?= $a['progress'][0] ?>/<?= $a['progress'][1] ?> câu</span><?php endif; ?>
                <?= adapt_effect_html($a['effect']) ?>
              </span>
            </span>
            <?php if ($a['status'] === 'open'): ?>
              <?php if ($role === 'student'): ?>
                <?php $go = $a['branch'] === 'task' && $a['skill_id'] ? url('practice', ['skill' => $a['skill_id']]) : ($a['lesson_id'] ? url('lesson', ['id' => $a['lesson_id']]) : null); ?>
                <span class="row">
                  <?php if ($go): ?><a class="btn btn-sm btn-primary" href="<?= e($go) ?>">Làm ngay</a><?php endif; ?>
                  <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="done"><input type="hidden" name="aid" value="<?= (int)$a['id'] ?>"><button class="btn btn-sm btn-outline" type="submit"><?= icon('check') ?><?= $a['branch'] === 'support' ? 'Em đã đọc' : 'Em đã xong' ?></button></form>
                </span>
              <?php elseif ($isStaff && ($role === 'admin' || (int)$a['teacher_id'] === (int)$u['id'])): ?>
                <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="aid" value="<?= (int)$a['id'] ?>"><button class="btn btn-sm btn-ghost" type="submit">Kết thúc</button></form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <aside class="stack">
    <?php if ($role === 'student'): ?>
      <?= checkin_card('week', (int)date('oW'), 'Tuần này em cảm thấy việc học thế nào?') ?>
    <?php endif; ?>
    <?php if ($isStaff): $cn = care_notes($sid, 6); ?>
      <section class="card" data-anim>
        <div class="card-head"><div><h2 style="margin:0"><?= icon('heart') ?> Sổ quan tâm</h2><small class="muted">Thầy cô đã hỏi han, liên hệ phụ huynh…</small></div><a class="small" href="<?= e(url('care')) ?>#s<?= (int)$sid ?>"><b>Ghi nhận</b></a></div>
        <?php if (!$cn): ?><p class="card-body muted small">Chưa có ghi nhận nào. Vào <a href="<?= e(url('care')) ?>#s<?= (int)$sid ?>">Tình hình học sinh</a> để ghi lại mỗi lần quan tâm em.</p>
        <?php else: ?><div class="list"><?php foreach ($cn as $n): ?>
          <div class="list-item"><span class="xp-ic"><?= icon(CARE_KINDS[$n['kind']][1] ?? 'check') ?></span><span class="meta grow"><b class="ellipsis"><?= e(CARE_KINDS[$n['kind']][0] ?? 'Ghi chú') ?></b>
            <small><?= e($n['author'] ?? '') ?> · <?= e(time_ago($n['created_at'])) ?><?= $n['state'] && isset(AFFECT_STATES[$n['state']]) ? ' · lúc đó em ' . AFFECT_STATES[$n['state']][0] . ' ' . e(mb_strtolower(AFFECT_STATES[$n['state']][1])) : '' ?></small>
            <?php if ($n['note']): ?><small class="adapt-msg"><?= e($n['note']) ?></small><?php endif; ?></span></div>
        <?php endforeach; ?></div><?php endif; ?>
      </section>
    <?php endif; ?>
    <section class="card" data-anim>
      <div class="card-head"><div><h2 style="margin:0">Phản hồi cảm xúc gần đây</h2><small class="muted">Học sinh chia sẻ sau bài học, bài kiểm tra, đề thi</small></div></div>
      <?php $ck = array_slice($model['raw']['checkins'], 0, 8); if (!$ck): ?>
        <p class="card-body muted small">Chưa có. <?= $role === 'student' ? 'Sau mỗi bài, em bấm biểu tượng cảm xúc để thầy cô hiểu em hơn nhé.' : 'Thẻ “Em thấy bài này thế nào?” hiện cuối mỗi bài học và trang kết quả.' ?></p>
      <?php else: ?>
        <div class="list">
          <?php foreach ($ck as $c): ?>
            <div class="list-item"><span class="mood-ic"><?= LC_MOODS[(int)$c['mood']][0] ?></span><span class="meta grow"><b class="ellipsis"><?= e($c['title'] ?: 'Hoạt động') ?></b>
              <small><?= e(LC_MOODS[(int)$c['mood']][1]) ?><?= $c['difficulty'] ? ' · thấy ' . mb_strtolower(LC_DIFF[(int)$c['difficulty']]) : '' ?> · <?= e(time_ago($c['created_at'])) ?></small>
              <?php if ($c['note']): ?><small class="adapt-msg"><?= e($c['note']) ?></small><?php endif; ?></span></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </aside>
</div>

<?php if ($role === 'student'): $v = fn($k) => (string)($pf[$k] ?? ''); ?>
<section class="card mt-3" id="survey" data-anim>
  <div class="card-head"><div><h2 style="margin:0">Phiếu “Về em”</h2><small class="muted">1 phút · giúp hệ thống hiểu mục tiêu và cách học của em<?= $pf ? ' · cập nhật ' . e(time_ago($pf['updated_at'])) : '' ?></small></div></div>
  <form method="post" action="<?= e($self) ?>" class="card-body survey"><?= csrf_field() ?><input type="hidden" name="action" value="profile">
    <?php
    $group = function (string $label, string $key, array $opts) use ($v) {
        echo '<fieldset class="sv-q"><legend>' . e($label) . '</legend><div class="chips">';
        foreach ($opts as $ok => $ol) echo '<label class="chip"><input type="radio" name="' . $key . '" value="' . e((string)$ok) . '"' . ($v($key) === (string)$ok ? ' checked' : '') . '><span>' . e($ol) . '</span></label>';
        echo '</div></fieldset>';
    };
    $group('Em học để làm gì?', 'goal', LP_GOALS);
    $group('Mỗi ngày em có thể dành bao lâu cho việc học ở đây?', 'daily_min', array_combine(LP_MINUTES, array_map(fn($m) => $m . ' phút', LP_MINUTES)));
    $group('Em thích học theo cách nào nhất?', 'prefer', LP_PREFER);
    $group('Khi gặp bài khó, em thường…', 'when_stuck', LP_STUCK);
    $group('Nhịp học hợp với em', 'pace', LP_PACE);
    $group('Hiện em thấy hứng thú với việc học thế nào?', 'motivation', LP_MOTIVATION);
    ?>
    <div class="field"><label for="sv-note">Em muốn thầy cô biết thêm điều gì? (không bắt buộc)</label><textarea id="sv-note" name="note" rows="2" maxlength="300" placeholder="VD: Em hay mất tập trung khi học video dài"><?= e($v('note')) ?></textarea></div>
    <div><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu phiếu</button></div>
  </form>
</section>
<?php endif; ?>
<?php app_end();
