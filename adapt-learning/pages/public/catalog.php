<?php
/** Danh mục khóa học công khai — ai cũng xem được */
$user = current_user();
$uid = $user ? (int)$user['id'] : null;
$subjects = rows("SELECT s.* FROM subjects s WHERE EXISTS (SELECT 1 FROM courses co WHERE co.subject_id = s.id AND co.listed = 1 AND co.status = 'published') ORDER BY s.sort_order, s.name");
$grades = rows("SELECT g.* FROM grades g WHERE EXISTS (SELECT 1 FROM courses co WHERE co.grade_id = g.id AND co.listed = 1 AND co.status = 'published') ORDER BY g.sort_order");
$f = ['q' => mb_substr(input('q'), 0, 80), 'subject' => input_int('subject'), 'grade' => input_int('grade'), 'price' => input('price'), 'sort' => input('sort', 'popular')];
$where = ['1=1']; $params = [];
if ($f['q'] !== '') { $where[] = '(co.title LIKE ? OR co.description LIKE ? OR s.name LIKE ?)'; $like = '%' . $f['q'] . '%'; array_push($params, $like, $like, $like); }
if ($f['subject']) { $where[] = 'co.subject_id = ?'; $params[] = $f['subject']; }
if ($f['grade']) { $where[] = 'co.grade_id = ?'; $params[] = $f['grade']; }
if ($f['price'] === 'free') $where[] = 'co.price = 0';
if ($f['price'] === 'paid') $where[] = 'co.price > 0';
$order = ['new' => 'co.id DESC', 'price_asc' => 'COALESCE(LEAST(co.price, co.sale_price), co.price) ASC, co.id DESC', 'price_desc' => 'COALESCE(LEAST(co.price, co.sale_price), co.price) DESC', 'rating' => 'rating DESC, n_reviews DESC'][$f['sort']] ?? 'co.featured DESC, n_students DESC, s.sort_order, g.sort_order, co.id DESC';
$courses = store_on() ? store_courses(implode(' AND ', $where), $params, $order, 600) : [];
$qs = fn(array $over) => url('catalog', array_filter(array_merge($f, $over), fn($v) => $v !== '' && $v !== 0 && $v !== 'popular'));
// Chia trang: mỗi trang 12 khóa
$perPage = 12; $total = count($courses); $pages = max(1, (int)ceil($total / $perPage));
$pg = min($pages, max(1, input_int('pg') ?: 1));
$shown = array_slice($courses, ($pg - 1) * $perPage, $perPage);
$pgUrl = fn(int $n) => url('catalog', array_filter(array_merge($f, ['pg' => $n > 1 ? $n : 0]), fn($v) => $v !== '' && $v !== 0 && $v !== 'popular')) . '#ds-khoa-hoc';

public_start('Khóa học', 'store');
site_header($f['price'] === 'free' ? 'free' : 'catalog');
?>
<main class="store">
  <section class="store-hero">
    <div class="wrap store-hero-in">
      <img class="store-art" src="assets/img/art/books.webp?v=<?= APP_VERSION ?>" alt="" aria-hidden="true">
      <h1 data-anim><?= $f['price'] === 'free' ? 'Khóa học miễn phí' : 'Khám phá khóa học' ?></h1>
      <p class="lead" data-anim>Học thử bài đầu miễn phí · học cùng thầy AI từng bước · học trọn đời<?= setting('store_note') ? ' · ' . e(setting('store_note')) : '' ?></p>
      <form class="store-search" method="get" data-anim role="search">
        <input type="hidden" name="p" value="catalog">
        <?php foreach (['subject', 'grade', 'price', 'sort'] as $k) if ($f[$k] && $f[$k] !== 'popular'): ?><input type="hidden" name="<?= $k ?>" value="<?= e((string)$f[$k]) ?>"><?php endif; ?>
        <?= icon('search') ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Bạn muốn học gì? Ví dụ: Toán 9, tiếng Anh, Python…" aria-label="Tìm khóa học">
        <button class="btn btn-red" type="submit">Tìm</button>
      </form>
    </div>
    <?= wave_divider() ?>
  </section>
  <div class="wrap store-body">
    <div class="store-filters" data-anim>
      <div class="chips" role="group" aria-label="Môn học">
        <a class="chip<?= !$f['subject'] ? ' on' : '' ?>" href="<?= e($qs(['subject' => 0])) ?>">Tất cả môn</a>
        <?php foreach ($subjects as $s): ?><a class="chip<?= $f['subject'] === (int)$s['id'] ? ' on' : '' ?>" href="<?= e($qs(['subject' => (int)$s['id']])) ?>" style="--c:<?= e($s['color']) ?>"><?= icon($s['icon']) ?><?= e($s['name']) ?></a><?php endforeach; ?>
      </div>
      <div class="row store-selects">
        <?php if ($grades): ?>
        <label class="sel"><span class="sr">Lớp</span><select data-nav-select aria-label="Lớp">
          <option value="<?= e($qs(['grade' => 0])) ?>">Mọi lớp</option>
          <?php foreach ($grades as $g): ?><option value="<?= e($qs(['grade' => (int)$g['id']])) ?>"<?= $f['grade'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?>
        </select></label>
        <?php endif; ?>
        <label class="sel"><span class="sr">Học phí</span><select data-nav-select aria-label="Học phí">
          <?php foreach (['' => 'Mọi học phí', 'free' => 'Miễn phí', 'paid' => 'Có phí'] as $k => $t): ?><option value="<?= e($qs(['price' => $k])) ?>"<?= $f['price'] === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
        </select></label>
        <label class="sel"><span class="sr">Sắp xếp</span><select data-nav-select aria-label="Sắp xếp">
          <?php foreach (['popular' => 'Phổ biến', 'new' => 'Mới nhất', 'rating' => 'Đánh giá cao', 'price_asc' => 'Giá thấp → cao', 'price_desc' => 'Giá cao → thấp'] as $k => $t): ?><option value="<?= e($qs(['sort' => $k])) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
        </select></label>
      </div>
    </div>
    <p class="muted small mt-2" id="ds-khoa-hoc"><?= $total ?> khóa học<?= $pages > 1 ? ' · trang ' . $pg . '/' . $pages : '' ?><?= $f['q'] !== '' ? ' cho “' . e($f['q']) . '”' : '' ?></p>
    <?php if (!$courses): ?>
      <div class="card mt-2"><?= empty_state('compass', 'Chưa tìm thấy khóa học phù hợp', 'Thử từ khóa khác hoặc bỏ bớt bộ lọc. Bạn cũng có thể hỏi tư vấn viên AI ở góc phải màn hình.', '<a class="btn btn-outline" href="' . e(url('catalog')) . '">Xem tất cả khóa học</a>') ?></div>
    <?php else: ?>
      <div class="grid g-3 shop-grid mt-2"><?php foreach ($shown as $co) echo course_card($co, $uid); ?></div>
      <?php if ($pages > 1): ?>
      <nav class="pager store-pager" aria-label="Chuyển trang">
        <?php if ($pg > 1): ?><a href="<?= e($pgUrl($pg - 1)) ?>" aria-label="Trang trước"><?= icon('chevron-left') ?></a><?php endif; ?>
        <?php for ($n = 1; $n <= $pages; $n++):
          if ($n !== 1 && $n !== $pages && abs($n - $pg) > 1) { if ($n === 2 || $n === $pages - 1) echo '<span class="gap">…</span>'; continue; } ?>
          <?php if ($n === $pg): ?><span class="on" aria-current="page"><?= $n ?></span><?php else: ?><a href="<?= e($pgUrl($n)) ?>"><?= $n ?></a><?php endif; ?>
        <?php endfor; ?>
        <?php if ($pg < $pages): ?><a href="<?= e($pgUrl($pg + 1)) ?>" aria-label="Trang sau"><?= icon('chevron-right') ?></a><?php endif; ?>
      </nav>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</main>
<?php site_footer(); echo advisor_widget(); public_end();
