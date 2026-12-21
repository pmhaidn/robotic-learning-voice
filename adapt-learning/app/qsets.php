<?php
/**
 * Thư mục câu hỏi (bộ câu hỏi): gom các câu nhập cùng một tệp / soạn cho cùng một bài,
 * để khi soạn bài kiểm tra trong khóa học, giáo viên chọn nhanh cả thư mục.
 */
declare(strict_types=1);

/** Có bảng thư mục chưa (trước khi nâng cấp CSDL thì trả về false để các trang vẫn chạy) */
function qsets_on(): bool
{
    static $on = null;
    return $on ??= (bool)val("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'question_sets'");
}

/** Các thư mục người dùng thấy được, kèm số câu. $all = true: mọi thư mục (quản trị, hoặc khi chọn câu cho bài) */
function qsets_for(array $u, bool $all = false): array
{
    if (!qsets_on()) return [];
    $own = ($u['role'] === 'admin' || $all) ? '1=1' : 's.owner_id = ' . (int)$u['id'];
    return rows("SELECT s.id, s.name, s.owner_id, s.subject_id, o.name owner_name, sj.name subject_name, COUNT(q.id) n
                   FROM question_sets s LEFT JOIN questions q ON q.set_id = s.id LEFT JOIN users o ON o.id = s.owner_id LEFT JOIN subjects sj ON sj.id = s.subject_id
                  WHERE $own GROUP BY s.id ORDER BY s.id DESC");
}

function qset(int $id): ?array
{
    return qsets_on() && $id ? row('SELECT * FROM question_sets WHERE id = ?', [$id]) : null;
}

function can_manage_qset(array $u, array $s): bool
{
    return $u['role'] === 'admin' || (int)$s['owner_id'] === (int)$u['id'];
}

/** Tạo thư mục mới (trùng tên của cùng người thì dùng lại thư mục cũ) */
function qset_create(array $u, string $name, ?int $subjectId = null): int
{
    $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, 160);
    if ($name === '') $name = 'Thư mục ngày ' . date('d/m/Y H:i');
    $old = val('SELECT id FROM question_sets WHERE owner_id = ? AND name = ?', [$u['id'], $name]);
    if ($old) return (int)$old;
    return insert('question_sets', ['owner_id' => $u['id'], 'name' => $name, 'subject_id' => $subjectId]);
}

/** Tên thư mục gợi ý từ tên tệp: "2.Câu hỏi trắc nghiệm Chương 2.txt" → "Câu hỏi trắc nghiệm Chương 2" */
function qset_name_from_file(string $file): string
{
    $n = pathinfo($file, PATHINFO_FILENAME);
    $n = str_replace(['_', '-'], ' ', $n);
    $n = preg_replace('/^\s*\d+\s*[.)]\s*/u', '', $n) ?? $n;
    return trim(preg_replace('/\s+/u', ' ', $n) ?? $n);
}

/** Ô chọn thư mục cho biểu mẫu (soạn câu, nhập tệp) */
function qset_select(array $u, ?int $current, string $name = 'set_id', bool $allowNew = false): string
{
    $h = '<select id="' . e($name) . '" name="' . e($name) . '">' . ($allowNew ? '<option value="new">+ Tạo thư mục mới</option>' : '') . '<option value=""' . (!$current && !$allowNew ? ' selected' : '') . '>Không xếp vào thư mục</option>';
    foreach (qsets_for($u) as $s) $h .= '<option value="' . (int)$s['id'] . '"' . ((int)$current === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . ' (' . (int)$s['n'] . ' câu)</option>';
    return $h . '</select>';
}

/** Ô lọc theo thư mục + nút chọn tất cả, đặt trong khung chọn câu hỏi (bài kiểm tra trong khóa học, đề luyện) */
function qset_picker_tools(array $u, array $pool): string
{
    if (!qsets_on()) return '';
    $ids = array_filter(array_map(fn($p) => (int)($p['set_id'] ?? 0), $pool));
    if (!$ids) return '';
    $cnt = array_count_values($ids);
    $sets = rows('SELECT id, name FROM question_sets WHERE id IN (' . in_list(array_keys($cnt)) . ') ORDER BY id DESC', array_keys($cnt));
    $h = '<div class="qset-tools"><span class="qset-ic">' . icon('folder') . '</span><select class="select-sm" data-set-filter aria-label="Lấy câu hỏi từ thư mục"><option value="">Tất cả thư mục trong ngân hàng</option>';
    foreach ($sets as $s) $h .= '<option value="' . (int)$s['id'] . '">' . e($s['name']) . ' · ' . (int)$cnt[(int)$s['id']] . ' câu</option>';
    return $h . '</select><button type="button" class="btn btn-outline btn-sm" data-set-all disabled>' . icon('check-circle') . 'Chọn cả thư mục</button></div>';
}

/** Đáp án đúng rút gọn để xem nhanh trong khung chọn câu */
function q_answer_brief(array $q): string
{
    $ans = q_answer($q);
    if (in_array($q['type'], ['single', 'multiple'], true)) {
        $opts = q_options($q);
        $parts = [];
        foreach ((array)$ans as $k) if (isset($opts[(int)$k])) $parts[] = chr(65 + (int)$k) . '. ' . mb_strimwidth(preg_replace('/\s+/u', ' ', strip_tags((string)$opts[(int)$k])) ?? '', 0, 80, '…');
        return implode(' · ', $parts);
    }
    if ($q['type'] === 'truefalse') return $ans ? 'Đúng' : 'Sai';
    if ($q['type'] === 'short') return mb_strimwidth(implode(' | ', (array)$ans), 0, 80, '…');
    return '';
}
