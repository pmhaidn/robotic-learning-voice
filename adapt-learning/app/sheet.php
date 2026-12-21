<?php
/** Đọc bảng tính Excel (.xlsx) và CSV không cần thư viện ngoài */
declare(strict_types=1);

function vn_key(string $s): string
{
    $s = mb_strtolower(trim($s));
    $from = ['à','á','ạ','ả','ã','â','ầ','ấ','ậ','ẩ','ẫ','ă','ằ','ắ','ặ','ẳ','ẵ','è','é','ẹ','ẻ','ẽ','ê','ề','ế','ệ','ể','ễ','ì','í','ị','ỉ','ĩ','ò','ó','ọ','ỏ','õ','ô','ồ','ố','ộ','ổ','ỗ','ơ','ờ','ớ','ợ','ở','ỡ','ù','ú','ụ','ủ','ũ','ư','ừ','ứ','ự','ử','ữ','ỳ','ý','ỵ','ỷ','ỹ','đ'];
    $to   = ['a','a','a','a','a','a','a','a','a','a','a','a','a','a','a','a','a','e','e','e','e','e','e','e','e','e','e','e','i','i','i','i','i','o','o','o','o','o','o','o','o','o','o','o','o','o','o','o','o','o','u','u','u','u','u','u','u','u','u','u','u','y','y','y','y','y','d'];
    return preg_replace('/[^a-z0-9]+/', '', str_replace($from, $to, $s));
}

/** Đọc tệp .xlsx (trang tính đầu tiên) mà không cần thư viện ngoài */
function read_xlsx(string $path): array
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('Máy chủ chưa bật tiện ích zip của PHP. Hãy lưu tệp dạng CSV (UTF-8) rồi nhập lại.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('Không mở được tệp Excel.');
    $shared = [];
    if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($xml);
        foreach ($sx->si as $si) {
            $t = '';
            if (isset($si->t)) $t = (string)$si->t;
            foreach ($si->r ?? [] as $r) $t .= (string)$r->t;
            $shared[] = $t;
        }
    }
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    if ($sheet === false) throw new RuntimeException('Không tìm thấy trang tính đầu tiên trong tệp Excel.');
    $sx = simplexml_load_string($sheet);
    $out = [];
    foreach ($sx->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            preg_match('/^([A-Z]+)/', (string)$c['r'], $m);
            $col = 0;
            foreach (str_split($m[1] ?? 'A') as $ch) $col = $col * 26 + (ord($ch) - 64);
            $type = (string)$c['t'];
            $v = $type === 's' ? ($shared[(int)$c->v] ?? '') : ($type === 'inlineStr' ? (string)$c->is->t : (string)$c->v);
            $cells[$col - 1] = trim($v);
        }
        if ($cells) {
            $max = max(array_keys($cells));
            $line = [];
            for ($i = 0; $i <= $max; $i++) $line[] = $cells[$i] ?? '';
            $out[] = $line;
        }
    }
    return $out;
}

function read_csv(string $path): array
{
    $raw = file_get_contents($path);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1258,Windows-1252,ISO-8859-1');
    $first = strtok($raw, "\n");
    $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
    $out = [];
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    while (($r = fgetcsv($fh, 0, $delim)) !== false) {
        if ($r !== [null]) $out[] = array_map('trim', $r);
    }
    fclose($fh);
    return $out;
}

/** Đọc tệp tải lên (xlsx/csv) thành mảng các dòng */
function read_sheet_upload(array $file): array
{
    if (empty($file['name'])) throw new RuntimeException('Vui lòng chọn tệp Excel hoặc CSV.');
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('Tải tệp lên không thành công.');
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) throw new RuntimeException('Chỉ nhận tệp .xlsx hoặc .csv. Với tệp .xls cũ, hãy lưu lại thành .xlsx.');
    return $ext === 'xlsx' ? read_xlsx($file['tmp_name']) : read_csv($file['tmp_name']);
}
