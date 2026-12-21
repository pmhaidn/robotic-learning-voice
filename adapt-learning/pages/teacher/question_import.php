<?php
/** Nhập câu hỏi hàng loạt: tệp Moodle (Aiken, GIFT, Moodle XML), Excel / CSV, hoặc dán từ Word */
$u = require_role('teacher', 'admin');
require_once ROOT . '/app/sheet.php';
require_once ROOT . '/app/qformats.php';

if (input('template') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-nhap-cau-hoi.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Câu hỏi', 'A', 'B', 'C', 'D', 'Đáp án', 'Độ khó', 'Chủ đề', 'Giải thích']);
    fputcsv($out, ['Căn bậc hai số học của 49 là:', '7', '-7', '±7', '2401', 'A', 'Dễ', 'Căn bậc hai', 'Vì 7 ≥ 0 và 7² = 49.']);
    fputcsv($out, ['Những số nào là số nguyên tố?', '2', '9', '11', '15', 'A,C', 'Vừa', 'Số nguyên tố', '9 = 3·3 và 15 = 3·5 là hợp số.']);
    fputcsv($out, ['Số 0 là số tự nhiên nhỏ nhất.', '', '', '', '', 'Đúng', 'Dễ', 'Số tự nhiên', '']);
    fputcsv($out, ['Tính 12 · 12', '', '', '', '', '144', 'Dễ', 'Phép nhân', 'Điền một số. Nhiều đáp án chấp nhận thì ngăn cách bằng dấu |']);
    exit;
}

/** Chuyển một bản ghi thô thành dữ liệu câu hỏi. Trả về [data|null, lỗi] */
function build_question(string $content, array $opts, string $answer, string $diff, string $topic, string $expl, ?string $typeHint = null): array
{
    $content = trim($content);
    $opts = array_values(array_filter(array_map('trim', $opts), fn($x) => $x !== ''));
    $answer = trim($answer);
    if ($content === '') return [null, 'Thiếu nội dung câu hỏi'];
    $k = vn_key($answer);
    $isTF = in_array($k, ['dung', 'sai', 'd', 's', 'true', 'false', 't', 'f'], true);
    $diffMap = ['de' => 'easy', 'easy' => 'easy', 'nhanbiet' => 'easy', 'vua' => 'medium', 'trungbinh' => 'medium', 'tb' => 'medium', 'medium' => 'medium', 'thonghieu' => 'medium',
                'kho' => 'hard', 'hard' => 'hard', 'vandung' => 'hard', 'vandungcao' => 'hard'];
    $difficulty = $diffMap[vn_key($diff)] ?? 'medium';
    $th = vn_key((string)$typeHint);
    $base = ['content' => $content, 'difficulty' => $difficulty, 'topic' => mb_substr($topic, 0, 120) ?: null, 'explanation' => $expl !== '' ? $expl : null];

    if (in_array($th, ['tuluan', 'essay', 'tl'], true)) {
        return [$base + ['type' => 'essay', 'options' => null, 'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE)], ''];
    }
    if (count($opts) >= 2 && !in_array($th, ['dien', 'dienđapan', 'short'], true)) {
        if (!preg_match_all('/[A-Fa-f]/', strtoupper(preg_replace('/[^A-Fa-f,;\s]/', '', $answer)), $m) || $answer === '') return [null, 'Thiếu đáp án đúng (A, B, C…)'];
        $idx = array_values(array_unique(array_map(fn($c) => ord(strtoupper($c)) - 65, $m[0])));
        foreach ($idx as $i) if ($i >= count($opts)) return [null, 'Đáp án ' . chr(65 + $i) . ' không có trong các phương án'];
        $multi = count($idx) > 1 || in_array($th, ['nhieudapan', 'multiple', 'nhieu'], true);
        return [$base + ['type' => $multi ? 'multiple' : 'single', 'options' => json_encode($opts, JSON_UNESCAPED_UNICODE), 'answer' => json_encode($multi ? $idx : $idx[0])], ''];
    }
    if ($isTF && !in_array($th, ['dien', 'short'], true)) {
        return [$base + ['type' => 'truefalse', 'options' => null, 'answer' => json_encode(in_array($k, ['dung', 'd', 'true', 't'], true) ? 0 : 1)], ''];
    }
    $acc = array_values(array_filter(array_map('trim', explode('|', $answer))));
    if (!$acc) return [null, 'Thiếu đáp án'];
    return [$base + ['type' => 'short', 'options' => null, 'answer' => json_encode($acc, JSON_UNESCAPED_UNICODE)], ''];
}

/** Đọc văn bản dán từ Word theo mẫu "Câu 1: … A. … *B. … Đáp án: B" */
function parse_pasted(string $text): array
{
    $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
    $blocks = preg_split('/\n\s*\n|\n(?=\s*(?:Câu|Cau|Question)\s*\d+\s*[:.)])/iu', trim($text));
    $out = [];
    foreach ($blocks as $b) {
        $content = []; $opts = []; $ans = ''; $expl = []; $mode = 'q'; $diff = ''; $topic = '';
        foreach (explode("\n", trim($b)) as $line) {
            $t = trim($line);
            if ($t === '') continue;
            if (preg_match('/^(\*)?\s*([A-Fa-f])\s*[.)]\s*(.+?)\s*(\(\*\)|\*)?$/u', $t, $m) && $mode !== 'e') {
                $opts[] = $m[3];
                if ($m[1] === '*' || !empty($m[4])) $ans .= chr(65 + count($opts) - 1);
                $mode = 'o';
                continue;
            }
            if (preg_match('/^(Đáp án|Dap an|ĐA|Answer)\s*[:：]\s*(.+)$/iu', $t, $m)) { $ans = $m[2]; continue; }
            if (preg_match('/^(Độ khó|Do kho|Mức độ)\s*[:：]\s*(.+)$/iu', $t, $m)) { $diff = $m[2]; continue; }
            if (preg_match('/^(Chủ đề|Chu de)\s*[:：]\s*(.+)$/iu', $t, $m)) { $topic = $m[2]; continue; }
            if (preg_match('/^(Lời giải|Loi giai|Giải thích|Hướng dẫn|HD)\s*[:：]\s*(.*)$/iu', $t, $m)) { $mode = 'e'; if ($m[2] !== '') $expl[] = $m[2]; continue; }
            if ($mode === 'e') { $expl[] = $t; continue; }
            if ($mode === 'q') $content[] = preg_replace('/^(Câu|Cau|Question)\s*\d+\s*[:.)]\s*/iu', '', $t);
        }
        if (!$content && !$opts) continue;
        $out[] = [implode("\n", $content), $opts, $ans, $diff, $topic, implode("\n", $expl)];
    }
    return $out;
}

/** Đọc tệp văn bản (Aiken, GIFT, XML) về UTF-8 */
function read_text_upload(array $file): string
{
    if (empty($file['name'])) throw new RuntimeException('Vui lòng chọn tệp câu hỏi.');
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('Tải tệp lên không thành công.');
    if ($file['size'] > 30 * 1024 * 1024) throw new RuntimeException('Tệp lớn hơn 30 MB.');
    $raw = (string)file_get_contents($file['tmp_name']);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-16');
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1258,Windows-1252,ISO-8859-1');
    return $raw;
}

$formats = [
    'auto'  => ['Tự nhận dạng', 'Theo đuôi tệp và nội dung (.xml, .gift, .txt, .xlsx, .csv)'],
    'xml'   => ['Moodle XML', 'Xuất từ ngân hàng câu hỏi Moodle. Giữ ảnh, công thức, lời giải, danh mục'],
    'gift'  => ['GIFT', 'Định dạng văn bản của Moodle: ::Tên:: Câu hỏi {=đúng ~sai ~sai #phản hồi}'],
    'aiken' => ['Aiken', 'Câu hỏi, các dòng A. B. C. D., dòng cuối ANSWER: B'],
    'excel' => ['Excel / CSV', 'Theo tệp mẫu của hệ thống (cột Câu hỏi, A, B, C, D, Đáp án…)'],
    'word'  => ['Văn bản kiểu Word', 'Câu 1: … A. … *B. … Đáp án: B · Lời giải: …'],
];

$result = null;
if (is_post()) {
    verify_csrf();
    $subjectId = input_int('subject_id') ?: null;
    $gradeId = input_int('grade_id') ?: null;
    $defTopic = mb_substr(input('topic'), 0, 120);
    $defDiff = input('difficulty');
    $records = [];   // dạng cũ: [vị trí, nội dung, phương án, đáp án, độ khó, chủ đề, lời giải, gợi ý dạng]
    $forms = [];     // dạng Moodle: [vị trí, dữ liệu biểu mẫu | null, lý do]
    $format = array_key_exists(input('format'), $formats) ? input('format') : 'auto';
    try {
        if (input('mode') === 'paste') {
            $raw = (string)($_POST['text'] ?? '');
            if (trim($raw) === '') throw new RuntimeException('Hãy dán nội dung câu hỏi vào ô bên dưới.');
            $pf = in_array(input('paste_format'), ['word', 'aiken', 'gift'], true) ? input('paste_format') : detect_qformat('', $raw);
            if ($pf === 'aiken') $forms = parse_aiken($raw);
            elseif ($pf === 'gift') $forms = parse_gift($raw);
            elseif ($pf === 'xml') $forms = parse_moodle_xml($raw);
            else foreach (parse_pasted($raw) as $i => $r) $records[] = ['Câu ' . ($i + 1), $r[0], $r[1], $r[2], $r[3] ?: $defDiff, $r[4] ?: $defTopic, $r[5], null];
        } else {
            $file = $_FILES['file'] ?? [];
            $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
            if ($format === 'auto') $format = in_array($ext, ['xlsx', 'csv'], true) ? 'excel' : 'text';
            if ($format === 'excel') {
            $data = read_sheet_upload($file);
            if (count($data) < 2) throw new RuntimeException('Tệp không có dữ liệu (cần dòng tiêu đề và ít nhất một dòng).');
            $alias = ['cauhoi' => 'q', 'noidung' => 'q', 'question' => 'q', 'a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D', 'e' => 'E', 'f' => 'F',
                      'phuongana' => 'A', 'phuonganb' => 'B', 'phuonganc' => 'C', 'phuongand' => 'D',
                      'dapan' => 'ans', 'dapandung' => 'ans', 'answer' => 'ans', 'dokho' => 'diff', 'mucdo' => 'diff', 'chude' => 'topic', 'topic' => 'topic',
                      'giaithich' => 'expl', 'loigiai' => 'expl', 'dang' => 'type', 'loai' => 'type', 'dangcau' => 'type'];
            $map = [];
            foreach ($data[0] as $i => $h) if (isset($alias[vn_key((string)$h)])) $map[$alias[vn_key((string)$h)]] ??= $i;
            if (!isset($map['q'], $map['ans'])) throw new RuntimeException('Không thấy cột "Câu hỏi" và "Đáp án" ở dòng đầu. Hãy dùng tệp mẫu.');
            foreach (array_slice($data, 1) as $n => $r) {
                $get = fn($k) => isset($map[$k]) ? trim((string)($r[$map[$k]] ?? '')) : '';
                if ($get('q') === '' && $get('ans') === '') continue;
                $records[] = ['Dòng ' . ($n + 2), $get('q'), array_map($get, ['A', 'B', 'C', 'D', 'E', 'F']), $get('ans'), $get('diff') ?: $defDiff, $get('topic') ?: $defTopic, $get('expl'), $get('type')];
            }
            } else {
                $raw = read_text_upload($file);
                if ($format === 'text') $format = detect_qformat((string)$file['name'], $raw);
                if ($format === 'xml') $forms = parse_moodle_xml($raw);
                elseif ($format === 'gift') $forms = parse_gift($raw);
                elseif ($format === 'aiken') $forms = parse_aiken($raw);
                else foreach (parse_pasted($raw) as $i => $r) $records[] = ['Câu ' . ($i + 1), $r[0], $r[1], $r[2], $r[3] ?: $defDiff, $r[4] ?: $defTopic, $r[5], null];
            }
        }
        if (!$records && !$forms) throw new RuntimeException('Không đọc được câu hỏi nào. Hãy kiểm tra lại định dạng tệp.');
        $result = ['created' => 0, 'skipped' => [], 'format' => $format, 'set' => null];
        db()->beginTransaction();
        $setId = null;
        if (qsets_on()) {
            $choice = input('set_choice');
            if ($choice === 'new') {
                $nm = trim(input('set_name'));
                if ($nm === '') $nm = input('mode') === 'paste' ? 'Câu hỏi dán ngày ' . date('d/m/Y H:i') : qset_name_from_file((string)($_FILES['file']['name'] ?? ''));
                $setId = qset_create($u, $nm, $subjectId);
            } elseif ((int)$choice && ($qs = qset((int)$choice)) && can_manage_qset($u, $qs)) {
                $setId = (int)$choice;
            }
            if ($setId) $result['set'] = qset($setId);
        }
        $newIds = [];
        foreach ($records as [$where, $content, $opts, $ans, $diff, $topic, $expl, $type]) {
            [$d, $err] = build_question($content, $opts, $ans, $diff, $topic, $expl, $type);
            if (!$d) { $result['skipped'][] = [$where, mb_strimwidth($content, 0, 60, '…'), $err]; continue; }
            $newIds[] = insert('questions', $d + ['owner_id' => $u['id'], 'subject_id' => $subjectId, 'grade_id' => $gradeId] + (qsets_on() ? ['set_id' => $setId] : []));
            $result['created']++;
        }
        $diffMap = ['de' => 'easy', 'vua' => 'medium', 'kho' => 'hard'];
        foreach ($forms as [$where, $in, $why]) {
            if (!$in) { $result['skipped'][] = [$where, '', $why]; continue; }
            $in += ['difficulty' => $diffMap[vn_key($defDiff)] ?? 'medium'];
            $in['topic'] = ($in['topic'] ?? null) ?: $defTopic;
            $in['subject_id'] = $subjectId; $in['grade_id'] = $gradeId;
            [$d, $errors] = question_from_input($in);
            if ($errors) { $result['skipped'][] = [$where, mb_strimwidth((string)($in['content'] ?? ''), 0, 60, '…'), implode(' ', $errors)]; continue; }
            $newIds[] = insert('questions', $d + ['owner_id' => $u['id']] + (qsets_on() ? ['set_id' => $setId] : []));
            $result['created']++;
        }
        if ($setId && !$result['created']) { q('DELETE FROM question_sets WHERE id = ? AND NOT EXISTS (SELECT 1 FROM questions WHERE set_id = ?)', [$setId, $setId]); $result['set'] = null; }
        db()->commit();
        // Câu chưa ghi mức nhận thức: hệ thống tự phân loại (tối đa 75 câu ngay, phần còn lại chạy nền)
        $nCls = 0;
        $pend = $newIds ? array_map('intval', array_column(rows('SELECT id FROM questions WHERE cog_level IS NULL AND id IN (' . in_list($newIds) . ')', $newIds), 'id')) : [];
        if ($pend) { @set_time_limit(300); try { $nCls = cog_classify_pending(75, array_slice($pend, 0, 75)); } catch (Throwable $e) { log_error($e); } }
        if ($result['created']) flash('success', 'Đã thêm ' . $result['created'] . ' câu hỏi vào ngân hàng' . ($result['set'] ? ', thư mục “' . $result['set']['name'] . '”' : '') . '.' . ($nCls ? ' Hệ thống đã tự xếp ' . $nCls . ' câu vào mức Nhận biết · Thông hiểu · Vận dụng · Vận dụng cao' . (ai_ready() ? ' bằng AI.' : '.') : ''));
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        if (!($ex instanceof RuntimeException)) log_error($ex);
        flash('error', $ex instanceof RuntimeException ? $ex->getMessage() : 'Không đọc được dữ liệu. Hãy kiểm tra định dạng và thử lại.');
        keep_old($_POST);
        redirect(url('t_qimport', input('mode') === 'paste' ? ['tab' => 'paste'] : []));
    }
}

$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
$defSubject = (int)(old('subject_id') ?: val('SELECT subject_id FROM questions WHERE owner_id = ? ORDER BY id DESC LIMIT 1', [$u['id']]) ?: val('SELECT subject_id FROM classes WHERE teacher_id = ? ORDER BY id DESC LIMIT 1', [$u['id']]));
$sample = "Câu 1: Nghiệm của phương trình \$x^2 - 5x + 6 = 0\$ là:\nA. \$x = 2; x = 3\$\nB. \$x = -2; x = -3\$\nC. \$x = 1; x = 6\$\nD. Vô nghiệm\nĐáp án: A\nLời giải: \$\\Delta = 25 - 24 = 1\$ nên \$x = \\frac{5 \\pm 1}{2}\$.\n\nCâu 2: Những số nào là số nguyên tố?\n*A. 2\nB. 9\n*C. 11\nD. 15\n\nCâu 3: Hàm số \$y = x^2\$ đồng biến khi \$x > 0\$.\nĐáp án: Đúng\n\nCâu 4: Tính \$\\sqrt{144}\$\nĐáp án: 12";
$giftSample = "// Chủ đề lưu thành “Chủ đề” trong ngân hàng\n\$CATEGORY: \$course\$/top/Phương trình bậc hai\n\n::Câu 1:: Phương trình \$x^2-4=0\$ có nghiệm là {=\$x=\\pm 2\$ ~\$x=2\$ ~\$x=4\$ ~Vô nghiệm #Chuyển vế rồi lấy căn}\n\n::Câu 2:: Hàm số \$y=2x+1\$ đồng biến trên \$\\mathbb\\{R\\}\$. {T}\n\n::Câu 3:: \$\\sqrt\\{49\\}\$ bằng bao nhiêu? {#7}\n\n::Câu 4:: Chọn các số chẵn {~%50%2 ~%50%4 ~%-100%3 ~%-100%5}\n\n::Câu 5:: Trình bày cách giải phương trình bậc hai. {}";
$aikenSample = "Thủ đô của Việt Nam là?\nA. Hà Nội\nB. Huế\nC. Đà Nẵng\nD. TP. Hồ Chí Minh\nANSWER: A\n\nGiá trị của \$2^{10}\$ là?\nA. 512\nB. 1024\nC. 2048\nD. 100\nANSWER: B";

app_start('Nhập câu hỏi', 't_questions');
page_head('Nhập câu hỏi từ tệp', 'Nhận tệp xuất từ Moodle (Moodle XML, GIFT, Aiken), Excel / CSV hoặc dán từ Word — giữ nguyên công thức Toán và hình ảnh',
    '<a class="btn btn-outline" href="' . e(url('t_qimport', ['template' => 1])) . '">' . icon('download') . 'Tải tệp Excel mẫu</a>',
    crumbs(['Ngân hàng câu hỏi' => url('t_questions'), 'Nhập câu hỏi' => null]));
?>
<a class="si-promo card" href="<?= e(url('t_smartimport')) ?>" data-anim><span class="si-badge"><?= icon('zap') ?></span><span class="grow"><b>Có sẵn đề trong Word, PDF hay ảnh chụp?</b><small class="muted">Dùng <u>Nhập đề thông minh</u>: thả tệp vào, hệ thống tự tách câu hỏi, công thức, đáp án — không cần chép theo mẫu.</small></span><?= icon('arrow-right') ?></a>
<?php if ($result): ?>
  <div class="card card-pad" data-anim>
    <div class="row" style="gap:16px">
      <span class="stat-ic green"><?= icon('check-circle') ?></span>
      <div class="grow"><b style="font-size:18px">Đã thêm <?= (int)$result['created'] ?> câu hỏi</b><div class="muted small">Định dạng: <?= e($formats[$result['format']][0] ?? 'Văn bản') ?> · <?= count($result['skipped']) ? count($result['skipped']) . ' câu bị bỏ qua, xem lý do bên dưới.' : 'Tất cả câu hỏi đều hợp lệ.' ?></div></div>
      <a class="btn btn-primary" href="<?= e(url('t_questions', array_filter(['set' => $result['set']['id'] ?? null]))) ?>"><?= icon($result['set'] ? 'folder' : 'database') ?><?= $result['set'] ? 'Xem thư mục “' . e($result['set']['name']) . '”' : 'Xem ngân hàng câu hỏi' ?></a>
    </div>
    <?php if ($result['set']): ?><p class="small muted" style="margin:10px 0 0">Khi soạn bài kiểm tra trong khóa học (hoặc đề luyện), chọn thư mục này ở khung <b>Câu hỏi trong bài</b> rồi bấm <b>Chọn cả thư mục</b> để lấy hết các câu.</p><?php endif; ?>
    <?php if ($result['skipped']): ?>
      <div class="table-wrap mt-2"><table class="table"><thead><tr><th>Vị trí</th><th>Câu hỏi</th><th>Lý do</th></tr></thead><tbody>
        <?php foreach ($result['skipped'] as [$w, $c, $why]): ?><tr><td class="small"><?= e($w) ?></td><td class="small"><?= e($c) ?></td><td><span class="badge b-red"><?= e($why) ?></span></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="grid g-main mt-3" novalidate>
  <?= csrf_field() ?>
  <section class="card" data-anim>
    <div data-tabs><div class="tabs" style="padding:0 18px">
      <button type="button" class="tab<?= input('tab') !== 'paste' ? ' active' : '' ?>" data-tab="tab-file"><?= icon('upload') ?>Nhập từ tệp</button>
      <button type="button" class="tab<?= input('tab') === 'paste' ? ' active' : '' ?>" data-tab="tab-paste"><?= icon('copy') ?>Dán văn bản</button>
    </div>
    <div class="card-body form" id="tab-file"<?= input('tab') === 'paste' ? ' hidden' : '' ?>>
      <div class="field"><span class="label">Định dạng tệp</span>
        <div class="fmt-list">
          <?php foreach ($formats as $k => [$lbl, $desc]): ?>
            <label class="fmt"><input type="radio" name="format" value="<?= $k ?>"<?= (old('format') ?: 'auto') === $k ? ' checked' : '' ?>><span><b><?= e($lbl) ?></b><small><?= e($desc) ?></small></span></label>
          <?php endforeach; ?>
        </div>
      </div>
      <label class="dropzone">
        <input type="file" name="file" accept=".xml,.gift,.txt,.xlsx,.csv" aria-label="Chọn tệp">
        <?= icon('upload') ?><b>Kéo tệp vào đây hoặc bấm để chọn</b><span class="small">.xml (Moodle XML) · .gift / .txt (GIFT, Aiken) · .xlsx / .csv · tối đa 30 MB</span>
        <div class="file-chosen"></div>
      </label>
      <details class="qexpl"><summary><?= icon('info') ?>Lấy tệp từ Moodle thế nào?</summary><div class="small" style="line-height:1.8">Trong khóa học Moodle: <b>Ngân hàng câu hỏi → Xuất</b> → chọn <b>Moodle XML</b> (giữ được ảnh và công thức) → chọn danh mục → <b>Xuất câu hỏi ra tệp</b>. Tải tệp .xml về rồi chọn ở đây. Các dạng được nhận: nhiều lựa chọn (một / nhiều đáp án), Đúng/Sai, trả lời ngắn, số, tự luận. Dạng ghép đôi, kéo thả, Cloze sẽ được báo bỏ qua.</div></details>
      <button class="btn btn-primary" type="submit" name="mode" value="file"><?= icon('upload') ?>Nhập câu hỏi từ tệp</button>
    </div>
    <div class="card-body form" id="tab-paste"<?= input('tab') !== 'paste' ? ' hidden' : '' ?>>
      <div class="field"><span class="label">Kiểu văn bản</span>
        <div class="segmented">
          <?php foreach (['word' => 'Kiểu Word', 'gift' => 'GIFT', 'aiken' => 'Aiken'] as $k => $lbl): ?><label><input type="radio" name="paste_format" value="<?= $k ?>"<?= (old('paste_format') ?: 'word') === $k ? ' checked' : '' ?>><span><?= $lbl ?></span></label><?php endforeach; ?>
        </div>
      </div>
      <div class="field">
        <label for="text">Dán các câu hỏi</label>
        <textarea id="text" name="text" class="no-math" style="min-height:340px;font-family:ui-monospace,Consolas,monospace;font-size:14px" placeholder="<?= e($sample) ?>"><?= e(old('text')) ?></textarea>
        <span class="hint" data-show-for="paste_format:word">Mỗi câu cách nhau một dòng trống hoặc bắt đầu bằng “Câu 1:”. Đáp án đúng: dấu <b>*</b> trước chữ cái (*B.) hoặc dòng <b>Đáp án: B</b>. Công thức viết trong <code>$…$</code>.</span>
        <span class="hint" data-show-for="paste_format:gift">GIFT: <code>{=đúng ~sai}</code>, <code>{T}</code>/<code>{F}</code>, <code>{#7}</code> câu số, <code>{}</code> tự luận. Trong công thức phải viết <code>\{ \}</code> thay cho dấu ngoặc nhọn.</span>
        <span class="hint" data-show-for="paste_format:aiken">Aiken: câu hỏi, các dòng <code>A.</code> <code>B.</code>…, dòng cuối <code>ANSWER: B</code>.</span>
      </div>
      <div class="row"><button class="btn btn-primary" type="submit" name="mode" value="paste"><?= icon('upload') ?>Nhập các câu đã dán</button>
        <button class="btn btn-ghost" type="button" data-sample-word="<?= e($sample) ?>" data-sample-gift="<?= e($giftSample) ?>" data-sample-aiken="<?= e($aikenSample) ?>" onclick="var f=(document.querySelector('input[name=paste_format]:checked')||{}).value||'word';document.getElementById('text').value=this.dataset['sample'+f.charAt(0).toUpperCase()+f.slice(1)]">Dùng ví dụ mẫu</button></div>
    </div></div>
  </section>

  <aside class="stack">
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Áp dụng cho các câu nhập</h2>
      <?php if (qsets_on()): $sc = (string)(old('set_choice') ?: 'new'); ?>
      <div class="field"><label for="set_choice">Lưu vào thư mục</label><?= str_replace('<option value="new">', '<option value="new"' . ($sc === 'new' ? ' selected' : '') . '>', qset_select($u, (int)$sc ?: null, 'set_choice', true)) ?></div>
      <div class="field" data-show-for="set_choice:new"><label for="set_name">Tên thư mục mới</label><input id="set_name" type="text" name="set_name" value="<?= e(old('set_name')) ?>" maxlength="160" placeholder="Để trống: lấy theo tên tệp"><span class="hint">VD tệp “2.Câu hỏi trắc nghiệm Chương 2.txt” → thư mục “Câu hỏi trắc nghiệm Chương 2”.</span></div>
      <?php endif; ?>
      <div class="field"><label for="subject_id">Môn học</label><select id="subject_id" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $defSubject === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)old('grade_id') === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="topic">Chủ đề mặc định</label><input id="topic" type="text" name="topic" value="<?= e(old('topic')) ?>" maxlength="120" placeholder="Dùng khi tệp không ghi chủ đề / danh mục"></div>
      <div class="field"><label for="difficulty">Độ khó mặc định</label><select id="difficulty" name="difficulty"><option value="Vừa">Vừa</option><option value="Dễ"<?= old('difficulty') === 'Dễ' ? ' selected' : '' ?>>Dễ</option><option value="Khó"<?= old('difficulty') === 'Khó' ? ' selected' : '' ?>>Khó</option></select></div>
    </section>
    <div class="card card-pad small muted" data-anim style="line-height:1.8">
      <b style="color:var(--ink)">Công thức Toán</b><br>Viết LaTeX giữa hai dấu <code>$</code>, ví dụ <code class="no-math">$\frac{1}{2}$</code>, <code class="no-math">$x^2$</code>. Tệp Moodle XML dùng <code class="no-math">\( … \)</code> hoặc <code class="no-math">$$ … $$</code> đều hiển thị đúng.
    </div>
  </aside>
</form>
<?php clear_old(); app_end();
