<?php
/**
 * Tự nhận biết cảm xúc học tập từ cách học sinh làm bài (không cần học sinh tự khai):
 *   - Bối rối: sai liên tiếp nhiều câu cùng chủ điểm, nghĩ rất lâu mà vẫn sai, xin gợi ý nhiều mà vẫn sai
 *   - Nản: bỏ dở phiên ngay sau chuỗi sai, bỏ dở bài kiểm tra, độ chính xác giảm mạnh so với tuần trước
 *   - Chán, hời hợt: trả lời quá nhanh (dưới 6 giây) mà sai — làm cho xong; lâu rồi không vào học
 *   - Mệt: cuối phiên dài làm sai nhiều hơn đầu phiên, học khuya
 *   - Hứng thú: tự giác ôn luyện, phiên dài làm đúng nhiều, chinh phục câu khó
 * Lời học sinh tự chia sẻ (nếu có) dùng để đối chiếu, không bắt buộc.
 */
declare(strict_types=1);

const AFFECT_STATES = [
    'engaged' => ['😄', 'Hứng thú', 'good'],
    'calm' => ['🙂', 'Ổn định', 'ok'],
    'confused' => ['😕', 'Bối rối', 'warn'],
    'frustrated' => ['😣', 'Nản', 'bad'],
    'bored' => ['🥱', 'Chán, hời hợt', 'warn'],
    'tired' => ['😩', 'Mệt', 'warn'],
];
const AFFECT_FAST = 6;      // trả lời dưới N giây coi là quá nhanh
const AFFECT_SLOW = 150;    // nghĩ quá N giây
const AFFECT_GAP = 900;     // cách nhau quá N giây là phiên mới

/** Phân tích N ngày gần đây. Trả về state, điểm từng trạng thái (0..1), bằng chứng, dải 14 ngày, điểm cảm xúc 0..100 */
function affect_infer(int $uid, int $days = 14): array
{
    static $memo = [];
    return $memo[$uid . ':' . $days] ??= affect_compute($uid, $days);
}

function affect_compute(int $uid, int $days): array
{
    $ev = rows("SELECT UNIX_TIMESTAMP(le.created_at) t, le.score, le.source, le.skill_id, le.ref, s.name skill, q.difficulty
                  FROM learn_events le LEFT JOIN skills s ON s.id = le.skill_id LEFT JOIN questions q ON q.id = le.question_id
                 WHERE le.user_id = ? AND le.created_at >= NOW() - INTERVAL ? DAY ORDER BY le.created_at, le.id", [$uid, $days]);
    $out = ['state' => null, 'scores' => [], 'evidence' => [], 'days' => [], 'score' => null, 'n' => count($ev)];
    $hints = (int)val("SELECT COUNT(*) FROM ai_logs WHERE user_id = ? AND feature IN ('hint','hw_hint') AND created_at >= NOW() - INTERVAL ? DAY", [$uid, $days]);
    $abandon = (int)val('SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NULL AND started_at >= NOW() - INTERVAL ? DAY AND started_at < NOW() - INTERVAL 2 HOUR', [$uid, $days])
             + (int)val('SELECT COUNT(*) FROM exam_attempts WHERE user_id = ? AND submitted_at IS NULL AND started_at >= NOW() - INTERVAL ? DAY AND started_at < NOW() - INTERVAL 3 HOUR', [$uid, $days]);
    $lastDay = val('SELECT MAX(day) FROM study_days WHERE user_id = ?', [$uid]);
    $idle = $lastDay ? (int)floor((strtotime('today') - strtotime((string)$lastDay)) / 86400) : null;
    if (!$ev && !$abandon) {
        if ($idle !== null && $idle >= 5) { $out['state'] = 'bored'; $out['scores'] = ['bored' => 0.5]; $out['evidence'][] = ['bored', $idle . ' ngày chưa vào học — có thể đang chán hoặc gặp khó khăn']; $out['score'] = 40; }
        return $out;
    }

    // Tách phiên học; thời gian trả lời = khoảng cách giữa hai câu liên tiếp trong phiên ôn luyện
    $sessions = []; $cur = []; $prev = null;
    foreach ($ev as $e) {
        $e['t'] = (int)$e['t']; $e['ok'] = (float)$e['score'] >= 0.5;
        if ($prev !== null && $e['t'] - $prev > AFFECT_GAP) { $sessions[] = $cur; $cur = []; }
        $e['rt'] = ($prev !== null && $e['source'] === 'practice' && $e['t'] - $prev <= AFFECT_GAP && $e['t'] - $prev > 0) ? $e['t'] - $prev : null;
        $cur[] = $e; $prev = $e['t'];
    }
    if ($cur) $sessions[] = $cur;

    $wrongRuns = []; $quitAfterFail = 0; $fast = 0; $fastWrong = 0; $practiceN = 0; $slowWrong = 0; $fatigue = 0; $goodSessions = 0; $hardOk = 0; $late = 0;
    $dayStat = [];
    foreach ($sessions as $si => $ss) {
        $run = 0; $runSkill = null;
        foreach ($ss as $i => $e) {
            $d = date('Y-m-d', $e['t']);
            $dayStat[$d] ??= ['n' => 0, 'ok' => 0, 'fastWrong' => 0, 'runs' => 0];
            $dayStat[$d]['n']++; if ($e['ok']) $dayStat[$d]['ok']++;
            $h = (int)date('G', $e['t']); if ($h >= 22 || $h < 5) $late++;
            if (!$e['ok']) { $run++; $runSkill = $e['skill'] ?: $runSkill; } else { if ($run >= 3) { $wrongRuns[] = $runSkill; $dayStat[$d]['runs']++; } $run = 0; }
            if ($e['ok'] && $e['difficulty'] === 'hard') $hardOk++;
            if ($e['source'] === 'practice') {
                $practiceN++;
                if ($e['rt'] !== null && $e['rt'] < AFFECT_FAST) { $fast++; if (!$e['ok']) { $fastWrong++; $dayStat[$d]['fastWrong']++; } }
                if ($e['rt'] !== null && $e['rt'] > AFFECT_SLOW && !$e['ok']) $slowWrong++;
            }
        }
        if ($run >= 3) { $wrongRuns[] = $runSkill; $dayStat[date('Y-m-d', end($ss)['t'])]['runs']++; if (end($ss)['source'] === 'practice') $quitAfterFail++; }
        $n = count($ss);
        if ($n >= 12) {
            $k = intdiv($n, 3);
            $first = array_sum(array_map(fn($e) => $e['ok'] ? 1 : 0, array_slice($ss, 0, $k))) / $k;
            $last = array_sum(array_map(fn($e) => $e['ok'] ? 1 : 0, array_slice($ss, -$k))) / $k;
            if ($first - $last >= 0.25) $fatigue++;
        }
        if ($n >= 8 && array_sum(array_map(fn($e) => $e['ok'] ? 1 : 0, $ss)) / $n >= 0.7) $goodSessions++;
    }
    $total = count($ev);
    $acc = fn(array $xs) => $xs ? array_sum(array_map(fn($e) => (float)$e['score'] >= 0.5 ? 1 : 0, $xs)) / count($xs) : null;
    $week = time() - 7 * 86400;
    $thisW = array_filter($ev, fn($e) => (int)$e['t'] >= $week); $prevW = array_filter($ev, fn($e) => (int)$e['t'] < $week);
    $drop = count($thisW) >= 8 && count($prevW) >= 8 ? $acc($prevW) - $acc($thisW) : 0;
    $selfInit = $practiceN + 8 * (int)val("SELECT COUNT(*) FROM exam_attempts a JOIN exams x ON x.id = a.exam_id AND x.audience = 'self' WHERE a.user_id = ? AND a.started_at >= NOW() - INTERVAL ? DAY", [$uid, $days]);

    // Điểm từng trạng thái (0..1)
    $runs = count($wrongRuns);
    $sc = [
        'confused' => min(1, $runs * 0.18 + $slowWrong * 0.08 + ($hints >= 5 && $runs ? 0.15 : 0)),
        'frustrated' => min(1, $quitAfterFail * 0.25 + $abandon * 0.2 + max(0, $drop - 0.1) * 2),
        'bored' => min(1, ($practiceN >= 8 ? ($fastWrong / $practiceN) * 2.2 : $fastWrong * 0.06) + ($idle !== null && $idle >= 5 ? 0.35 : 0)),
        'tired' => min(1, $fatigue * 0.3 + ($total >= 15 ? max(0, $late / $total - 0.2) * 1.5 : 0)),
        'engaged' => min(1, $goodSessions * 0.2 + min(0.3, $selfInit / 100) + min(0.2, $hardOk * 0.04) + ($drop < -0.1 ? 0.15 : 0)),
    ];
    $sc = array_map(fn($v) => round($v, 2), $sc);
    $neg = $sc; unset($neg['engaged']); arsort($neg);
    $topNeg = array_key_first($neg);
    $state = $neg[$topNeg] >= 0.4 && $neg[$topNeg] >= $sc['engaged'] - 0.1 ? $topNeg : ($sc['engaged'] >= 0.35 ? 'engaged' : 'calm');

    // Bằng chứng dễ hiểu
    $E = [];
    if ($runs) { $sk = array_count_values(array_filter($wrongRuns)); arsort($sk); $E[] = ['confused', $runs . ' lần sai liên tiếp từ 3 câu trở lên' . ($sk ? ' (nhiều nhất ở ' . array_key_first($sk) . ')' : '')]; }
    if ($slowWrong) $E[] = ['confused', $slowWrong . ' câu nghĩ rất lâu (trên ' . intdiv(AFFECT_SLOW, 60) . ' phút) mà vẫn sai'];
    if ($hints >= 5) $E[] = [$runs ? 'confused' : 'engaged', 'Xin gợi ý ' . $hints . ' lần' . ($runs ? ' nhưng vẫn sai nhiều' : ' để tự gỡ bài')];
    if ($quitAfterFail) $E[] = ['frustrated', 'Bỏ dở ' . $quitAfterFail . ' phiên ôn luyện ngay sau chuỗi câu sai'];
    if ($abandon) $E[] = ['frustrated', 'Bắt đầu rồi bỏ dở ' . $abandon . ' bài kiểm tra / đề thi'];
    if ($drop >= 0.12) $E[] = ['frustrated', 'Tỉ lệ đúng tuần này giảm ' . (int)round($drop * 100) . ' điểm so với tuần trước'];
    if ($drop <= -0.12) $E[] = ['engaged', 'Tỉ lệ đúng tuần này tăng ' . (int)round(-$drop * 100) . ' điểm so với tuần trước'];
    if ($fastWrong >= 3) $E[] = ['bored', $fastWrong . ' câu trả lời quá nhanh (dưới ' . AFFECT_FAST . ' giây) và sai — có dấu hiệu làm cho xong'];
    if ($idle !== null && $idle >= 5) $E[] = ['bored', $idle . ' ngày chưa vào học'];
    if ($fatigue) $E[] = ['tired', $fatigue . ' phiên dài mà cuối phiên làm sai nhiều hơn hẳn đầu phiên'];
    if ($total >= 15 && $late / $total > 0.3) $E[] = ['tired', (int)round($late * 100 / $total) . '% số câu làm sau 22 giờ'];
    if ($goodSessions) $E[] = ['engaged', $goodSessions . ' phiên học dài làm đúng từ 70% trở lên'];
    if ($hardOk >= 3) $E[] = ['engaged', 'Làm đúng ' . $hardOk . ' câu khó'];
    if ($selfInit >= 20) $E[] = ['engaged', 'Tự giác ôn luyện ' . $practiceN . ' câu ngoài bài được giao'];

    // Dải 14 ngày: trạng thái từng ngày có học
    $daysOut = [];
    for ($i = 13; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $s = $dayStat[$d] ?? null;
        if (!$s) { $daysOut[] = [$d, null]; continue; }
        $a = $s['ok'] / max(1, $s['n']);
        $st = $s['runs'] >= 2 ? 'frustrated' : ($s['runs'] === 1 && $a < 0.6 ? 'confused' : ($s['fastWrong'] >= 3 ? 'bored' : ($a >= 0.75 && $s['n'] >= 8 ? 'engaged' : 'calm')));
        $daysOut[] = [$d, $st];
    }

    $score = 62 + 38 * $sc['engaged'] - 30 * $sc['confused'] - 40 * $sc['frustrated'] - 30 * $sc['bored'] - 22 * $sc['tired'];
    $out['state'] = $state; $out['scores'] = $sc; $out['evidence'] = $E; $out['days'] = $daysOut;
    $out['score'] = (int)max(0, min(100, round($score)));
    return $out;
}

/** Nhãn ngắn kèm biểu tượng */
function affect_label(?string $state): string
{
    if (!$state || !isset(AFFECT_STATES[$state])) return '—';
    return AFFECT_STATES[$state][0] . ' ' . AFFECT_STATES[$state][1];
}
