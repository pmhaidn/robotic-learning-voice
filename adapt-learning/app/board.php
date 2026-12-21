<?php
/** Bảng tin lớp: giáo viên đăng thông báo / sự kiện / bài viết; học sinh và phụ huynh xem, bình luận, thả cảm xúc */
declare(strict_types=1);

function board_emojis(): array { return ['👍', '❤️', '👏', '😮', '🎉']; }

/** Quyền trên bảng tin của lớp: manage (giáo viên lớp, quản trị) | member (học sinh) | parent | null */
function board_access(int $classId, array $u): ?string
{
    $c = row('SELECT id, teacher_id, status FROM classes WHERE id = ?', [$classId]);
    if (!$c) return null;
    if ($u['role'] === 'admin' || ($u['role'] === 'teacher' && (int)$c['teacher_id'] === (int)$u['id'])) return 'manage';
    if ($c['status'] !== 'active') return null;
    if ($u['role'] === 'student' && val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$classId, $u['id']])) return 'member';
    if ($u['role'] === 'parent' && val('SELECT 1 FROM parent_links pl JOIN class_students cs ON cs.student_id = pl.student_id WHERE pl.parent_id = ? AND cs.class_id = ?', [$u['id'], $classId])) return 'parent';
    return null;
}

function board_kind_label(string $k): string
{
    return ['post' => 'Bài viết', 'announce' => 'Thông báo', 'event' => 'Sự kiện'][$k] ?? $k;
}

/** Số bài mới kể từ lần cuối người dùng xem bảng tin lớp */
function board_unread(int $classId, int $uid): int
{
    $seen = val('SELECT seen_at FROM board_seen WHERE user_id = ? AND class_id = ?', [$uid, $classId]);
    return (int)val('SELECT COUNT(*) FROM class_posts WHERE class_id = ? AND (author_id IS NULL OR author_id <> ?)' . ($seen ? ' AND created_at > ?' : ''), $seen ? [$classId, $uid, $seen] : [$classId, $uid]);
}

function board_mark_seen(int $classId, int $uid): void
{
    q('INSERT INTO board_seen (user_id, class_id, seen_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE seen_at = NOW()', [$uid, $classId]);
}

/** Người nhận thông báo của lớp: học sinh (+ phụ huynh nếu $parents) */
function board_audience(int $classId, bool $parents): array
{
    $ids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$classId]), 'student_id'));
    if ($parents && $ids) $ids = array_merge($ids, array_map('intval', array_column(rows('SELECT DISTINCT parent_id FROM parent_links WHERE student_id IN (' . in_list($ids) . ')', $ids), 'parent_id')));
    return array_values(array_unique($ids));
}

/** Bài viết mới nhất của các lớp (cho trang tổng quan) */
function board_latest(array $classIds, int $limit = 3): array
{
    if (!$classIds) return [];
    return rows('SELECT p.*, cl.name class_name, u.name author_name, u.avatar_color FROM class_posts p JOIN classes cl ON cl.id = p.class_id LEFT JOIN users u ON u.id = p.author_id
                  WHERE p.class_id IN (' . in_list($classIds) . ') ORDER BY p.pinned DESC, p.created_at DESC LIMIT ' . (int)$limit, $classIds);
}

/** Tóm tắt nội dung bài (bỏ định dạng) */
function board_excerpt(string $body, int $len = 140): string
{
    $t = preg_replace(['/\[\[graph.*?\]\]/su', '/!\[[^\]]*\]\([^)]*\)/u', '/[*_#>`]/u'], ['(đồ thị)', '(ảnh)', ''], $body);
    return mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $t)), 0, $len, '…');
}
