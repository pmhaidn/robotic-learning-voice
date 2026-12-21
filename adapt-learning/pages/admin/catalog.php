<?php
/** Quản trị: khối lớp và môn học */
$u = require_role('admin');
if (is_post()) {
    verify_csrf();
    $action = input('action');
    $levels = ['tieu_hoc', 'thcs', 'thpt', 'dai_hoc'];
    switch ($action) {
        case 'grade_save':
            $name = input('name');
            $level = in_array(input('level'), $levels, true) ? input('level') : 'thcs';
            if ($name === '') { flash('error', 'Vui lòng nhập tên khối.'); break; }
            if ($gid = input_int('id')) update('grades', ['name' => $name, 'level' => $level, 'sort_order' => input_int('sort_order')], 'id = ?', [$gid]);
            else insert('grades', ['name' => $name, 'level' => $level, 'sort_order' => input_int('sort_order') ?: (int)val('SELECT COALESCE(MAX(sort_order),0)+1 FROM grades')]);
            flash('success', 'Đã lưu khối ' . $name . '.');
            break;
        case 'grade_delete':
            q('DELETE FROM grades WHERE id = ?', [input_int('id')]);
            flash('success', 'Đã xóa khối. Các lớp, học sinh thuộc khối này được giữ lại (bỏ trống khối).');
            break;
        case 'subject_save':
            // Web chỉ dạy môn Toán: không thêm môn mới, chỉ sửa màu/biểu tượng của môn Toán
            if (!input_int('id') || input_int('id') !== math_subject_id()) { flash('info', 'Toán Thích Ứng chỉ dành cho môn Toán nên không thêm môn khác được.'); break; }
            $name = input('name');
            $color = preg_match('/^#[0-9a-f]{6}$/i', input('color')) ? input('color') : '#1D3B9A';
            $ic = array_key_exists(input('icon'), subject_icon_options()) ? input('icon') : 'book';
            if ($name === '') { flash('error', 'Vui lòng nhập tên môn.'); break; }
            if ($sid = input_int('id')) update('subjects', ['name' => $name, 'color' => $color, 'icon' => $ic, 'sort_order' => input_int('sort_order')], 'id = ?', [$sid]);
            else insert('subjects', ['name' => $name, 'color' => $color, 'icon' => $ic, 'sort_order' => input_int('sort_order') ?: (int)val('SELECT COALESCE(MAX(sort_order),0)+1 FROM subjects')]);
            flash('success', 'Đã lưu môn ' . $name . '.');
            break;
        case 'subject_delete':
            if (input_int('id') === math_subject_id()) { flash('info', 'Không xóa được môn Toán: đây là môn duy nhất của web.'); break; }
            q('DELETE FROM subjects WHERE id = ?', [input_int('id')]);
            flash('success', 'Đã xóa môn học. Lớp và khóa học liên quan được giữ lại (bỏ trống môn).');
            break;
    }
    redirect(url('a_catalog') . (str_starts_with($action, 'subject') ? '#subjects' : '#grades'));
}
$grades = rows('SELECT g.*, (SELECT COUNT(*) FROM classes c WHERE c.grade_id = g.id) n FROM grades g ORDER BY sort_order, id');
$subjects = rows('SELECT s.*, (SELECT COUNT(*) FROM classes c WHERE c.subject_id = s.id) n FROM subjects s ORDER BY sort_order, id');
$icons = subject_icon_options();

app_start('Khối & môn học', 'a_catalog');
page_head('Khối & môn học', 'Danh mục dùng khi tạo lớp, khóa học và đăng ký học sinh.');
?>
<div class="grid g-2" style="align-items:start">
  <section class="card" id="subjects" data-anim>
    <div class="card-head"><h2>Môn học <span class="badge"><?= count($subjects) ?></span></h2><span class="badge b-blue">Chỉ môn Toán</span></div>
    <p class="small muted" style="margin:0 16px 8px">Toán Thích Ứng chỉ dạy môn Toán: lớp, khóa học, câu hỏi, đề thi đều tự gắn môn Toán. Thầy cô chỉ sửa được màu và biểu tượng.</p>
    <div class="list">
      <?php foreach ($subjects as $s): ?>
        <div class="list-item">
          <?= subject_tile($s['icon'], $s['color'], 'sm') ?>
          <span class="meta"><b><?= e($s['name']) ?></b><small><?= (int)$s['n'] ?> lớp · thứ tự <?= (int)$s['sort_order'] ?></small></span>
          <button class="btn btn-sm btn-icon btn-ghost" type="button" data-modal-open="subject-<?= (int)$s['id'] ?>" aria-label="Sửa môn <?= e($s['name']) ?>"><?= icon('edit') ?></button>
          <?php if ((int)$s['id'] !== math_subject_id()): ?><form method="post" data-confirm="Xóa môn <?= e($s['name']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="subject_delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Xóa môn <?= e($s['name']) ?>"><?= icon('trash') ?></button></form><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card" id="grades" data-anim>
    <div class="card-head"><h2>Khối lớp <span class="badge"><?= count($grades) ?></span></h2><button class="btn btn-sm btn-primary" type="button" data-modal-open="grade-new"><?= icon('plus') ?>Thêm khối</button></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Khối</th><th>Cấp</th><th>Lớp</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($grades as $g): ?>
          <tr><td><b><?= e($g['name']) ?></b></td><td><span class="badge <?= ['tieu_hoc' => 'b-green', 'thcs' => 'b-blue', 'thpt' => 'b-red', 'dai_hoc' => 'b-amber'][$g['level']] ?? 'b-blue' ?>"><?= e(level_label($g['level'])) ?></span></td><td><?= (int)$g['n'] ?></td>
            <td class="text-right nowrap"><button class="btn btn-sm btn-icon btn-ghost" type="button" data-modal-open="grade-<?= (int)$g['id'] ?>" aria-label="Sửa"><?= icon('edit') ?></button>
              <form method="post" style="display:inline" data-confirm="Xóa <?= e($g['name']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="grade_delete"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Xóa"><?= icon('trash') ?></button></form></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
</div>

<?php foreach ($subjects as $s): $key = $s['id'] ? $s['id'] : 'new'; ?>
<dialog class="modal" id="subject-<?= $key ?>">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="subject_save"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
    <div class="modal-head"><h2><?= $s['id'] ? 'Sửa môn học' : 'Thêm môn học' ?></h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="sn-<?= $key ?>">Tên môn</label><input id="sn-<?= $key ?>" type="text" name="name" value="<?= e($s['name']) ?>" required maxlength="80"></div>
      <div class="form-row">
        <div class="field"><label for="si-<?= $key ?>">Biểu tượng</label><select id="si-<?= $key ?>" name="icon"><?php foreach ($icons as $k => $lbl): ?><option value="<?= e($k) ?>"<?= $s['icon'] === $k ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="sc-<?= $key ?>">Màu</label><input id="sc-<?= $key ?>" type="color" name="color" value="<?= e($s['color']) ?>" style="height:46px;padding:4px;border:1.5px solid var(--line);border-radius:12px;width:100%"></div>
      </div>
      <div class="field"><label for="so-<?= $key ?>">Thứ tự hiển thị</label><input id="so-<?= $key ?>" type="number" name="sort_order" value="<?= (int)$s['sort_order'] ?>"></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu</button></div>
  </form>
</dialog>
<?php endforeach; ?>

<?php foreach (array_merge([['id' => 0, 'name' => '', 'level' => 'thcs', 'sort_order' => 0]], $grades) as $g): $key = $g['id'] ? $g['id'] : 'new'; ?>
<dialog class="modal" id="grade-<?= $key ?>">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="grade_save"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
    <div class="modal-head"><h2><?= $g['id'] ? 'Sửa khối' : 'Thêm khối' ?></h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="gn-<?= $key ?>">Tên khối</label><input id="gn-<?= $key ?>" type="text" name="name" value="<?= e($g['name']) ?>" required maxlength="50" placeholder="VD: Lớp 10"></div>
      <div class="form-row">
        <div class="field"><label for="gl-<?= $key ?>">Cấp học</label><select id="gl-<?= $key ?>" name="level"><?php foreach (['tieu_hoc', 'thcs', 'thpt', 'dai_hoc'] as $lv): ?><option value="<?= $lv ?>"<?= $g['level'] === $lv ? ' selected' : '' ?>><?= e(level_label($lv)) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="go-<?= $key ?>">Thứ tự</label><input id="go-<?= $key ?>" type="number" name="sort_order" value="<?= (int)$g['sort_order'] ?>"></div>
      </div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu</button></div>
  </form>
</dialog>
<?php endforeach; ?>
<?php app_end();
