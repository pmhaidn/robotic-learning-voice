<?php
/** Học sinh: chi tiết một lớp và các khóa học của lớp */
$u = require_role('student');
$id = input_int('id');
$c = row("SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name, t.avatar_color, t.email teacher_email, g.name grade_name
            FROM classes cl JOIN class_students cs ON cs.class_id = cl.id AND cs.student_id = ?
       LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN users t ON t.id = cl.teacher_id LEFT JOIN grades g ON g.id = cl.grade_id
           WHERE cl.id = ?", [$u['id'], $id]);
if (!$c) { render_error(404, 'Bạn chưa tham gia lớp này hoặc lớp không tồn tại.'); return; }

if (is_post() && input('action') === 'leave') {
    verify_csrf();
    q('DELETE FROM class_students WHERE class_id = ? AND student_id = ?', [$id, $u['id']]);
    flash('success', 'Bạn đã rời lớp ' . $c['name'] . '.');
    redirect(url('classes'));
}

$courses = rows("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published'
                  LEFT JOIN subjects s ON s.id = co.subject_id WHERE cc.class_id = ? ORDER BY co.title", [$id]);
$classmates = (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$id]);
$p = class_progress($id, (int)$u['id']);

app_start($c['name'], 'classes');
page_head($c['name'], e(($c['subject_name'] ?? 'Lớp học') . ($c['grade_name'] ? ' · ' . $c['grade_name'] : '')),
    '<form method="post" data-confirm="Rời lớp ' . e($c['name']) . '? Tiến độ học của bạn vẫn được giữ lại." data-danger>' . csrf_field() . '<input type="hidden" name="action" value="leave"><button class="btn btn-ghost">' . icon('logout') . 'Rời lớp</button></form>',
    crumbs(['Lớp của tôi' => url('classes'), $c['name'] => null]));
?>
<div class="grid g-main">
  <section>
    <h2 style="font-size:19px;margin-bottom:14px">Khóa học của lớp</h2>
    <?php if (!$courses): ?>
      <div class="card"><?= empty_state('book-open', 'Giáo viên chưa giao khóa học nào', 'Bạn sẽ được thông báo khi có bài giảng mới.') ?></div>
    <?php else: ?>
      <div class="stack">
        <?php foreach ($courses as $co): $cp = course_progress((int)$co['id'], (int)$u['id']);
          $chapters = (int)val('SELECT COUNT(*) FROM chapters WHERE course_id = ?', [$co['id']]); ?>
          <a class="card hover class-card" href="<?= e(url('course', ['id' => $co['id']])) ?>" data-anim style="flex-direction:row;align-items:center;gap:18px">
            <?= subject_tile($co['subject_icon'], $co['subject_color'], 'lg') ?>
            <div class="grow"><h3><?= e($co['title']) ?></h3><div class="sub"><?= $chapters ?> chương · <?= $cp['total'] ?> bài</div>
              <div class="row mt-1" style="flex-wrap:nowrap"><div class="grow"><?= progress_bar($cp['pct'], $cp['pct'] >= 100 ? 'done' : '') ?></div><b class="small"><?= $cp['pct'] ?>%</b></div></div>
            <span class="btn btn-sm btn-outline"><?= $cp['done'] ? 'Học tiếp' : 'Bắt đầu' ?><?= icon('arrow-right') ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
  <aside class="stack">
    <?php $bl = board_latest([$id], 2); $bu = board_unread($id, (int)$u['id']); ?>
    <a class="card card-pad board-mini" href="<?= e(url('board', ['class' => $id])) ?>" data-anim>
      <div class="row-between"><h2 class="card-title" style="margin:0"><?= icon('message') ?> Bảng tin lớp</h2><?= $bu ? '<span class="badge b-red">' . $bu . ' mới</span>' : '' ?></div>
      <?php if (!$bl): ?><p class="small muted" style="margin:8px 0 0">Chưa có thông báo nào.</p><?php endif; ?>
      <?php foreach ($bl as $b): ?><div class="bm-item"><span class="badge <?= $b['kind'] === 'announce' ? 'b-red' : ($b['kind'] === 'event' ? 'b-amber' : 'b-blue') ?>"><?= e(board_kind_label($b['kind'])) ?></span> <span class="small"><?= e(board_excerpt($b['body'], 90)) ?></span><small class="muted"><?= e(time_ago($b['created_at'])) ?></small></div><?php endforeach; ?>
    </a>
    <div class="card card-pad" data-anim>
      <h2 class="card-title">Tiến độ của bạn</h2>
      <div class="row mt-2" style="gap:18px;flex-wrap:nowrap">
        <div class="ring" data-ring="<?= $p['pct'] ?>" style="width:96px;height:96px"><svg viewBox="0 0 120 120"><circle class="track" cx="60" cy="60" r="50"/><circle class="bar" cx="60" cy="60" r="50"/></svg><div class="ring-label"><b style="font-size:22px"><?= $p['pct'] ?>%</b></div></div>
        <div class="small muted"><b style="color:var(--ink);font-size:20px;display:block"><?= $p['done'] ?>/<?= $p['total'] ?></b>bài đã học xong</div>
      </div>
    </div>
    <div class="card card-pad" data-anim>
      <h2 class="card-title">Giáo viên</h2>
      <?php if ($c['teacher_name']): ?>
        <div class="person mt-2"><?= avatar(['name' => $c['teacher_name'], 'avatar_color' => $c['avatar_color']], 'lg') ?><span><b><?= e($c['teacher_name']) ?></b><small><?= e($c['teacher_email']) ?></small></span></div>
      <?php else: ?><p class="muted small mt-1">Chưa có giáo viên phụ trách.</p><?php endif; ?>
      <div class="row-between mt-3 small"><span class="muted">Sĩ số</span><b><?= $classmates ?> học sinh</b></div>
      <div class="row-between mt-1 small"><span class="muted">Mã lớp</span><code><?= e($c['join_code']) ?></code></div>
      <?php if ($c['description']): ?><p class="small muted mt-2"><?= e($c['description']) ?></p><?php endif; ?>
    </div>
  </aside>
</div>
<?php app_end();
