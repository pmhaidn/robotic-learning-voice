<?php
/** Học thử một bài (công khai, không cần tài khoản) */
$user = current_user();
$id = input_int('id');
$l = row("SELECT l.*, ch.course_id, ch.title chapter_title, co.title course_title, co.listed, co.status course_status, co.price, co.sale_price
            FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE l.id = ?", [$id]);
if (!$l || !$l['is_preview'] || $l['type'] === 'quiz' || $l['status'] !== 'published' || !$l['listed'] || $l['course_status'] !== 'published') {
    http_response_code(404); render_error(404, 'Bài học thử không tồn tại.'); return;
}
$cid = (int)$l['course_id'];
if ($user && $user['role'] === 'student' && student_can_view_course((int)$user['id'], $cid)) redirect(url('lesson', ['id' => $id]));
$file = $l['file_path'] && is_file(ROOT . '/' . $l['file_path']) ? $l['file_path'] : null;
$ext = $file ? strtolower(pathinfo($file, PATHINFO_EXTENSION)) : '';
$embed = embed_url($l['media_url']);
$script = aic_script($l);
$others = rows("SELECT l.id, l.title, l.type FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND l.is_preview = 1 AND l.status = 'published' AND l.type <> 'quiz' AND l.id <> ? ORDER BY ch.sort_order, l.sort_order LIMIT 5", [$cid, $id]);
$co = ['price' => $l['price'], 'sale_price' => $l['sale_price']];

public_start('Học thử · ' . $l['title'], 'store');
site_header('catalog');
?>
<main class="store">
  <div class="wrap preview-wrap">
    <nav class="small cp-crumbs mt-3"><a href="<?= e(url('c', ['id' => $cid])) ?>"><?= icon('arrow-left') ?><?= e($l['course_title']) ?></a></nav>
    <div class="row mt-1"><span class="badge b-green"><?= icon('play') ?>Học thử miễn phí</span><span class="badge"><?= e(lesson_type_label($l['type'])) ?></span></div>
    <h1 class="mt-1"><?= e($l['title']) ?></h1>
    <div class="preview-grid mt-2">
      <div class="stack">
        <?php if ($l['type'] === 'video' && ($file && in_array($ext, ['mp4', 'webm'], true))): ?>
          <div class="player"><video controls preload="metadata" playsinline src="<?= e($file) ?>#t=0.5"></video></div>
        <?php elseif ($embed && in_array($l['type'], ['video', 'slide', 'document'], true)): ?>
          <div class="player"><iframe src="<?= e($embed) ?>" title="<?= e($l['title']) ?>" allow="accelerometer; encrypted-media; gyroscope; picture-in-picture" allowfullscreen loading="lazy"></iframe></div>
        <?php elseif ($file && $ext === 'pdf'): ?>
          <div class="player doc"><iframe src="<?= e($file) ?>#view=FitH" title="<?= e($l['title']) ?>"></iframe></div>
        <?php endif; ?>
        <?php if (lecture_data($l)): ?><?= lecture_block($l, preg_replace('/\s*[–-].*$/u', '', $l['course_title'])) ?><?php endif; ?>
        <?php if (trim((string)$l['content']) !== ''): ?><?= lecture_data($l) ? '' : slideshow_button('#lesson-notes', $l['title'], $l['course_title'], lesson_slide_count($l['content'])) ?><article class="card card-pad reading" id="lesson-notes"><?= render_text($l['content']) ?></article><?php endif; ?>
        <?php if ($script): ?>
          <div class="card card-pad ai-teach-cta">
            <span class="ai-orb"><?= icon('sparkle') ?></span>
            <span class="grow"><b>Bài này có thầy AI dạy từng bước</b><small><?= count($script['steps']) ?> ý · thầy hỏi lại sau mỗi ý, sai thì giảng lại cách khác. <?= $user ? 'Ghi danh khóa học để học cùng thầy AI.' : 'Đăng ký miễn phí để trải nghiệm.' ?></small></span>
          </div>
        <?php endif; ?>
      </div>
      <aside class="card card-pad preview-buy">
        <div class="small muted">Thích bài này?</div>
        <h3><?= e($l['course_title']) ?></h3>
        <?= price_html($co, 'lg') ?>
        <a class="btn btn-red btn-block mt-2" href="<?= e(url('c', ['id' => $cid])) ?>"><?= course_price($co) > 0 ? icon('cart') . 'Mua khóa học' : icon('play-solid') . 'Ghi danh miễn phí' ?></a>
        <?php if ($others): ?><div class="small muted mt-3">Bài học thử khác</div>
          <?php foreach ($others as $o): ?><a class="preview-other" href="<?= e(url('preview', ['id' => $o['id']])) ?>"><?= icon(lesson_type_icon($o['type'])) ?><?= e($o['title']) ?></a><?php endforeach; ?>
        <?php endif; ?>
      </aside>
    </div>
  </div>
</main>
<?php site_footer(); echo advisor_widget(); public_end();
