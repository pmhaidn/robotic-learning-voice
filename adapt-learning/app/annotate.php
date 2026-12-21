<?php
/**
 * AI khoanh lỗi trên ảnh bài làm viết tay: chuẩn hóa dữ liệu đánh dấu (box_2d 0–1000 kiểu Gemini)
 * và vẽ lớp khoanh vùng + đánh số + danh sách giải thích. Dùng chung cho bài tập về nhà, câu tự luận trong bài kiểm tra / đề thi.
 */
declare(strict_types=1);

/** Phần hướng dẫn AI trả về các vùng đánh dấu */
function ann_prompt_rules(int $nImages): string
{
    return "\nKHOANH LỖI TRÊN BÀI LÀM" . ($nImages ? " (có $nImages ảnh, đánh số theo thứ tự gửi: 1, 2…)" : '') . ":\n"
        . "- Đọc kỹ chữ viết tay của học sinh. Với MỖI chỗ sai (sai kiến thức, tính toán, lập luận, thiếu bước, sai đơn vị, sai chính tả quan trọng) tạo một mục trong \"marks\".\n"
        . "- \"img\": số thứ tự ảnh chứa chỗ đó; 0 nếu chỗ đó nằm trong phần học sinh gõ chữ.\n"
        . "- \"box_2d\": [ymin, xmin, ymax, xmax] tọa độ chuẩn hóa 0–1000 trên ảnh đó, khoanh VỪA KHÍT đúng dòng / cụm chữ sai (không khoanh cả trang). Bỏ trống [] nếu img = 0.\n"
        . "- \"kind\": \"error\" (sai), \"ok\" (bước làm đúng đáng khen, tối đa 3 mục) hoặc \"note\" (chưa sai nhưng nên trình bày lại).\n"
        . "- \"title\": tên lỗi thật ngắn (≤ 8 chữ); \"quote\": chép lại đúng đoạn học sinh viết ở chỗ đó; \"note\": vì sao sai, 1–2 câu, xưng \"em\"; \"fix\": cách viết / kết quả đúng (công thức LaTeX trong \$…\$).\n"
        . "- Tối đa 12 mục, sắp theo thứ tự từ trên xuống dưới. Không bịa lỗi; bài đúng hết thì chỉ ghi các mục \"ok\".\n";
}

/** Làm sạch danh sách đánh dấu AI trả về */
function ann_parse($raw, int $nImages): array
{
    $out = [];
    foreach ((array)$raw as $m) {
        if (!is_array($m)) continue;
        $img = max(0, min($nImages, (int)($m['img'] ?? 0)));
        $b = array_values(array_map('floatval', (array)($m['box_2d'] ?? $m['box'] ?? [])));
        $box = null;
        if ($img > 0 && count($b) === 4) {
            [$y1, $x1, $y2, $x2] = $b;
            if (max($b) <= 1.0 && max($b) > 0) { $y1 *= 1000; $x1 *= 1000; $y2 *= 1000; $x2 *= 1000; }
            $y1 = max(0, min(1000, $y1)); $y2 = max(0, min(1000, $y2)); $x1 = max(0, min(1000, $x1)); $x2 = max(0, min(1000, $x2));
            if ($y2 < $y1) [$y1, $y2] = [$y2, $y1];
            if ($x2 < $x1) [$x1, $x2] = [$x2, $x1];
            if ($y2 - $y1 >= 4 && $x2 - $x1 >= 4 && ($y2 - $y1) * ($x2 - $x1) < 900000) $box = [(int)$y1, (int)$x1, (int)$y2, (int)$x2];
        }
        $kind = in_array($m['kind'] ?? '', ['error', 'ok', 'note'], true) ? $m['kind'] : 'error';
        $t = fn($k, $n) => mb_substr(trim((string)($m[$k] ?? '')), 0, $n);
        if ($t('title', 80) === '' && $t('note', 600) === '') continue;
        $out[] = ['img' => $box ? $img : 0, 'box' => $box, 'kind' => $kind, 'title' => $t('title', 80), 'quote' => $t('quote', 300), 'note' => $t('note', 600), 'fix' => $t('fix', 600)];
        if (count($out) >= 14) break;
    }
    usort($out, fn($a, $b) => [$a['img'] ?: 999, $a['box'][0] ?? 0] <=> [$b['img'] ?: 999, $b['box'][0] ?? 0]);
    return $out;
}

/**
 * Vẽ bài làm có khoanh lỗi.
 * $imgs: [1 => ['src' => url, 'name' => tên], ...] (đánh số giống thứ tự gửi cho AI)
 * $marks: kết quả ann_parse. $opt: ['title' => tiêu đề, 'hide' => mảng số thứ tự mục bị giáo viên bỏ]
 */
function ann_view(array $imgs, array $marks, array $opt = []): string
{
    $hide = array_map('intval', (array)($opt['hide'] ?? []));
    $vis = [];
    foreach (array_values($marks) as $i => $m) if (!empty($opt['editable']) || !in_array($i, $hide, true)) $vis[$i] = $m;
    $count = ['error' => 0, 'ok' => 0, 'note' => 0];
    foreach ($vis as $m) $count[$m['kind']]++;
    $lbl = ['error' => 'Chỗ sai', 'ok' => 'Làm tốt', 'note' => 'Lưu ý'];
    $h = '<div class="ann" data-ann>';
    $h .= '<div class="ann-bar">' . (!empty($opt['title']) ? '<b class="ann-title">' . icon('eye-scan') . e($opt['title']) . '</b>' : '')
        . '<span class="ann-legend">' . implode('', array_map(fn($k) => $count[$k] ? '<span class="k-' . $k . '"><i></i>' . $count[$k] . ' ' . mb_strtolower($lbl[$k]) . '</span>' : '', array_keys($count))) . '</span>'
        . ($imgs ? '<button type="button" class="btn btn-ghost btn-sm" data-ann-toggle>' . icon('eye') . '<span>Ẩn khoanh</span></button>' : '') . '</div>';
    if ($imgs) {
        $h .= '<div class="ann-pages' . (count($imgs) > 1 ? ' multi' : '') . '">';
        foreach ($imgs as $no => $im) {
            $svg = ''; $pins = '';
            $n = 0;
            foreach ($vis as $i => $m) {
                $n++;
                if ($m['img'] !== $no || !$m['box']) continue;
                [$y1, $x1, $y2, $x2] = $m['box'];
                $cx = ($x1 + $x2) / 2; $cy = ($y1 + $y2) / 2; $rx = ($x2 - $x1) / 2 + 14; $ry = ($y2 - $y1) / 2 + 16;
                $svg .= '<ellipse class="ann-sh k-' . $m['kind'] . '" data-n="' . $n . '" cx="' . round($cx) . '" cy="' . round($cy) . '" rx="' . round($rx) . '" ry="' . round($ry) . '" pathLength="100" vector-effect="non-scaling-stroke" style="--d:' . ($n * 0.12) . 's"/>';
                $px = max(2, min(97, ($x2 + 10) / 10)); $py = max(2, min(97, ($y1 - 6) / 10));
                $pins .= '<button type="button" class="ann-pin k-' . $m['kind'] . '" data-n="' . $n . '" style="left:' . round($px, 1) . '%;top:' . round($py, 1) . '%;--d:' . ($n * 0.12 + .3) . 's" aria-label="' . e($lbl[$m['kind']] . ' ' . $n . ': ' . $m['title']) . '">' . $n . '</button>';
            }
            $h .= '<figure class="ann-page"><div class="ann-img"><img src="' . e($im['src']) . '" alt="' . e('Bài làm trang ' . $no) . '" loading="lazy">'
                . '<svg class="ann-svg" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true">' . $svg . '</svg>' . $pins . '</div>'
                . '<figcaption><span>' . (count($imgs) > 1 ? 'Trang ' . $no : 'Ảnh bài làm') . '</span><a href="' . e($im['src']) . '" target="_blank" rel="noopener">' . icon('eye', 'ic-xs') . 'Ảnh gốc</a></figcaption></figure>';
        }
        $h .= '</div>';
    }
    if ($vis) {
        $h .= '<ol class="ann-list">';
        $n = 0;
        foreach ($vis as $i => $m) {
            $n++;
            $h .= '<li class="ann-it k-' . $m['kind'] . '" data-n="' . $n . '" tabindex="0"><span class="ann-num">' . $n . '</span><div class="grow">'
                . '<div class="ann-it-h"><b>' . e($m['title'] ?: $lbl[$m['kind']]) . '</b><span class="ann-tag">' . $lbl[$m['kind']] . ($m['img'] && count($imgs) > 1 ? ' · trang ' . $m['img'] : '') . '</span>'
                . (!empty($opt['editable']) ? '<label class="ann-keep" title="Bỏ chọn nếu đánh dấu này không đúng — học sinh sẽ không thấy"><input type="checkbox" form="' . e((string)$opt['editable']) . '" name="ann_keep[]" value="' . $i . '"' . (in_array($i, $hide, true) ? '' : ' checked') . '> Gửi cho HS</label>' : '') . '</div>'
                . ($m['quote'] !== '' ? '<div class="ann-quote">' . rich_text($m['quote']) . '</div>' : '')
                . ($m['note'] !== '' ? '<div class="ann-note">' . rich_text($m['note']) . '</div>' : '')
                . ($m['fix'] !== '' ? '<div class="ann-fix"><b>' . ($m['kind'] === 'ok' ? 'Vì sao tốt' : 'Sửa lại') . ':</b> ' . rich_text($m['fix']) . '</div>' : '')
                . '</div></li>';
        }
        $h .= '</ol>';
    } elseif ($marks) {
        $h .= '<p class="small muted">Giáo viên đã ẩn các đánh dấu.</p>';
    }
    return $h . '</div>';
}

/* ---------- Ảnh bài làm của câu tự luận (bài kiểm tra / đề thi) ---------- */

/** Bài tự luận lưu dạng chuỗi: phần chữ + các dòng [[ảnh:answers/…]] */
function essay_split($given): array
{
    $s = is_string($given) ? $given : '';
    $photos = [];
    $text = preg_replace_callback('/\[\[ảnh:(answers\/[0-9]+\/[0-9]{6}\/[a-f0-9]{20,40}\.(?:jpg|png|webp))\]\]/u', function ($m) use (&$photos) { $photos[] = $m[1]; return ''; }, $s);
    return [trim((string)$text), array_values(array_unique($photos))];
}

function essay_join(string $text, array $photos): string
{
    return trim($text . ($photos ? "\n\n" . implode("\n", array_map(fn($p) => '[[ảnh:' . $p . ']]', $photos)) : ''));
}

function essay_photo_url(string $path): string
{
    return url('answer_photo', ['f' => $path]);
}

/** Hiển thị bài tự luận đã nộp (chữ + ảnh, có khoanh lỗi nếu AI đã chấm) */
function essay_answer_html($given, ?array $mark): string
{
    [$text, $photos] = essay_split($given);
    $h = $text !== '' ? '<div class="essay-answer">' . nl2br(e($text)) . '</div>' : '';
    $marks = (array)($mark['marks'] ?? []);
    if ($photos || $marks) {
        $imgs = [];
        foreach ($photos as $i => $p) $imgs[$i + 1] = ['src' => essay_photo_url($p), 'name' => 'Trang ' . ($i + 1)];
        $h .= ann_view($imgs, $marks, ['title' => $marks ? 'AI khoanh lỗi trên bài làm' : '', 'hide' => $mark['hide'] ?? []]);
    }
    return $h ?: '<div class="essay-answer"><span class="muted">(Bỏ trống)</span></div>';
}
