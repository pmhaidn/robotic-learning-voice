<?php
/**
 * Đọc đề thi từ tệp Word (.docx): chữ, công thức Equation (OMML → LaTeX), hình ảnh,
 * và định dạng đánh dấu đáp án (gạch chân, tô màu, tô nền, in đậm).
 * Không cần thư viện ngoài; tự giải nén nếu máy chủ chưa bật tiện ích zip.
 */
declare(strict_types=1);

const DX_MARK_ON = "\u{E000}";   // bắt đầu đoạn được đánh dấu (gạch chân / màu / tô nền)
const DX_MARK_OFF = "\u{E001}";
const DX_BOLD_ON = "\u{E002}";
const DX_BOLD_OFF = "\u{E003}";

/* ---------------- Giải nén tối giản ---------------- */
function dx_zip_read(string $path): array
{
    $out = [];
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($path) !== true) throw new RuntimeException('Không mở được tệp Word. Hãy lưu lại dạng .docx rồi thử lại.');
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = $z->getNameIndex($i);
            if (preg_match('~^word/(document\.xml|numbering\.xml|_rels/document\.xml\.rels|media/.+)$~', $n)) $out[$n] = $z->getFromIndex($i);
        }
        $z->close();
        return $out;
    }
    $data = (string)file_get_contents($path);
    $eocd = strrpos($data, "PK\x05\x06");
    if ($eocd === false) throw new RuntimeException('Tệp không phải định dạng .docx. Nếu là .doc (Word cũ), hãy mở bằng Word và Lưu thành .docx.');
    $cd = unpack('Vsize/Voffset', substr($data, $eocd + 12, 8));
    $p = $cd['offset'];
    $end = $p + $cd['size'];
    while ($p < $end && substr($data, $p, 4) === "PK\x01\x02") {
        $h = unpack('vmethod/x8/Vcsize/Vusize/vnlen/velen/vclen/x8/Vlocal', substr($data, $p + 10, 36));
        $name = substr($data, $p + 46, $h['nlen']);
        $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        if (!preg_match('~^word/(document\.xml|numbering\.xml|_rels/document\.xml\.rels|media/.+)$~', $name)) continue;
        $lh = unpack('vnlen/velen', substr($data, $h['local'] + 26, 4));
        $raw = substr($data, $h['local'] + 30 + $lh['nlen'] + $lh['elen'], $h['csize']);
        $out[$name] = $h['method'] === 8 ? (string)@gzinflate($raw) : $raw;
    }
    return $out;
}

/* ---------------- Công thức Word (OMML) → LaTeX ---------------- */
function dx_sym(string $s): string
{
    static $map = null;
    $map ??= ['≤' => '\le ', '≥' => '\ge ', '≠' => '\ne ', '±' => '\pm ', '∓' => '\mp ', '×' => '\times ', '÷' => '\div ', '·' => '\cdot ', '⋅' => '\cdot ', '∙' => '\cdot ',
        '∞' => '\infty ', 'π' => '\pi ', 'α' => '\alpha ', 'β' => '\beta ', 'γ' => '\gamma ', 'δ' => '\delta ', 'Δ' => '\Delta ', 'ε' => '\varepsilon ', 'θ' => '\theta ', 'λ' => '\lambda ',
        'μ' => '\mu ', 'σ' => '\sigma ', 'φ' => '\varphi ', 'ϕ' => '\phi ', 'ω' => '\omega ', 'Ω' => '\Omega ', 'ρ' => '\rho ', 'τ' => '\tau ', 'η' => '\eta ', 'Φ' => '\Phi ', 'Σ' => '\Sigma ', 'Π' => '\Pi ',
        '→' => '\to ', '←' => '\leftarrow ', '⇒' => '\Rightarrow ', '⇔' => '\Leftrightarrow ', '⇐' => '\Leftarrow ', '↔' => '\leftrightarrow ', '∈' => '\in ', '∉' => '\notin ', '⊂' => '\subset ', '⊃' => '\supset ',
        '⊆' => '\subseteq ', '⊇' => '\supseteq ', '∪' => '\cup ', '∩' => '\cap ', '∅' => '\varnothing ', 'ℝ' => '\mathbb{R}', 'ℕ' => '\mathbb{N}', 'ℤ' => '\mathbb{Z}', 'ℚ' => '\mathbb{Q}', 'ℂ' => '\mathbb{C}',
        '∀' => '\forall ', '∃' => '\exists ', '°' => '^{\circ}', '∠' => '\angle ', '△' => '\triangle ', '∆' => '\Delta ', '⊥' => '\perp ', '∥' => '\parallel ', '≈' => '\approx ', '≡' => '\equiv ', '∼' => '\sim ',
        '≅' => '\cong ', '∝' => '\propto ', '…' => '\ldots ', '⋯' => '\cdots ', '−' => '-', '′' => "'", '″' => "''", '∂' => '\partial ', '∇' => '\nabla ', '√' => '\surd ', '¬' => '\neg ', '∧' => '\wedge ', '∨' => '\vee ',
        '{' => '\{', '}' => '\}', '%' => '\%', '#' => '\#', '&' => '', '​' => ''];
    return strtr($s, $map);
}

function dx_m(DOMElement $el, string $name): ?DOMElement
{
    foreach ($el->childNodes as $c) if ($c instanceof DOMElement && $c->localName === $name) return $c;
    return null;
}

function dx_mval(?DOMElement $el, string $prop, ?string $def = null): ?string
{
    if (!$el) return $def;
    $p = dx_m($el, $prop);
    if (!$p) return $def;
    $v = $p->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 'val');
    return $v !== '' ? $v : ($p->hasAttribute('m:val') ? $p->getAttribute('m:val') : $def);
}

function dx_mkids(?DOMElement $el): string
{
    if (!$el) return '';
    $s = '';
    foreach ($el->childNodes as $c) if ($c instanceof DOMElement) $s .= dx_omml($c);
    return $s;
}

function dx_brace(string $s): string { return '{' . trim($s) . '}'; }

function dx_omml(DOMElement $el): string
{
    $n = $el->localName;
    $k = fn(string $name) => dx_mkids(dx_m($el, $name));
    switch ($n) {
        case 'oMathPara':
            $parts = [];
            foreach ($el->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'oMath') $parts[] = dx_omml($c);
            return implode(' \\\\ ', $parts);
        case 'oMath': case 'e': case 'num': case 'den': case 'sup': case 'sub': case 'deg': case 'fName': case 'lim': case 'box': case 'phant':
            return dx_mkids($el);
        case 'r':
            $t = '';
            foreach ($el->getElementsByTagNameNS('*', 't') as $tn) $t .= $tn->textContent;
            $nor = ($rp = dx_m($el, 'rPr')) && dx_m($rp, 'nor');
            if ($nor || preg_match('/[À-ỹ]/u', $t) && preg_match('/\p{L}{2,}/u', $t) && !preg_match('/^(sin|cos|tan|cot|log|ln|lim|max|min)$/', $t)) return '\text{' . str_replace(['{', '}'], ['\{', '\}'], $t) . '}';
            return dx_sym($t);
        case 'f':
            $type = dx_mval(dx_m($el, 'fPr'), 'type', 'bar');
            if ($type === 'lin') return $k('num') . '/' . $k('den');
            if ($type === 'noBar') return '\binom' . dx_brace($k('num')) . dx_brace($k('den'));
            return '\frac' . dx_brace($k('num')) . dx_brace($k('den'));
        case 'sSup': return dx_brace($k('e')) . '^' . dx_brace($k('sup'));
        case 'sSub': return dx_brace($k('e')) . '_' . dx_brace($k('sub'));
        case 'sSubSup': return dx_brace($k('e')) . '_' . dx_brace($k('sub')) . '^' . dx_brace($k('sup'));
        case 'sPre': return '{}_' . dx_brace($k('sub')) . '^' . dx_brace($k('sup')) . dx_brace($k('e'));
        case 'rad':
            $deg = trim($k('deg'));
            $hide = dx_mval(dx_m($el, 'radPr'), 'degHide');
            return ($deg === '' || $hide === '1' || $hide === 'on') ? '\sqrt' . dx_brace($k('e')) : '\sqrt[' . $deg . ']' . dx_brace($k('e'));
        case 'd':
            $pr = dx_m($el, 'dPr');
            $beg = dx_mval($pr, 'begChr', '(');
            $end = dx_mval($pr, 'endChr', ')');
            $sep = dx_mval($pr, 'sepChr', '|');
            $es = [];
            foreach ($el->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'e') $es[] = dx_omml($c);
            $inner = implode(' ' . dx_delim($sep, true) . ' ', $es);
            if ($beg === '{' && ($end === '' || $end === null)) {
                $arr = $el->getElementsByTagNameNS('*', 'eqArr');
                if ($arr->length) return '\begin{cases} ' . str_replace(['\begin{array}{l} ', ' \end{array}'], '', $inner) . ' \end{cases}';
            }
            if ($beg === '[' && $end === '[') return '\left[' . $inner . '\right[';
            return '\left' . dx_delim((string)$beg) . ' ' . $inner . ' \right' . dx_delim((string)$end);
        case 'eqArr':
            $rows = [];
            foreach ($el->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'e') $rows[] = dx_omml($c);
            return '\begin{array}{l} ' . implode(' \\\\ ', $rows) . ' \end{array}';
        case 'nary':
            $pr = dx_m($el, 'naryPr');
            $chr = dx_mval($pr, 'chr', '∫');
            $op = ['∑' => '\sum', '∏' => '\prod', '∫' => '\int', '∬' => '\iint', '∭' => '\iiint', '∮' => '\oint', '⋃' => '\bigcup', '⋂' => '\bigcap'][$chr] ?? dx_sym($chr);
            $sub = trim($k('sub')); $sup = trim($k('sup'));
            return $op . ($sub !== '' ? '_' . dx_brace($sub) : '') . ($sup !== '' ? '^' . dx_brace($sup) : '') . ' ' . $k('e');
        case 'func':
            $fn = trim($k('fName'));
            $name = preg_replace('/\s+/', '', $fn);
            if (in_array($name, ['sin', 'cos', 'tan', 'cot', 'log', 'ln', 'lim', 'max', 'min', 'exp', 'lg', 'arcsin', 'arccos', 'arctan', 'tg', 'cotg'], true)) $fn = in_array($name, ['tg', 'cotg', 'lg'], true) ? '\operatorname{' . $name . '}' : '\\' . $name;
            return $fn . ' ' . $k('e');
        case 'limLow':
            $base = trim($k('e'));
            if (preg_replace('/\s+/', '', $base) === 'lim') $base = '\lim';
            return $base . '_' . dx_brace($k('lim'));
        case 'limUpp': return '\overset' . dx_brace($k('lim')) . dx_brace($k('e'));
        case 'acc':
            $chr = dx_mval(dx_m($el, 'accPr'), 'chr', "\u{0302}");
            $body = $k('e');
            $cmd = ["\u{0302}" => '\widehat', '^' => '\widehat', "\u{20D7}" => '\overrightarrow', '→' => '\overrightarrow', "\u{20D1}" => '\overrightarrow', "\u{0305}" => '\overline', '¯' => '\overline', "\u{0303}" => '\widetilde', '~' => '\widetilde', "\u{0307}" => '\dot', "\u{0308}" => '\ddot', "\u{030C}" => '\check'][$chr] ?? '\widehat';
            return $cmd . dx_brace($body);
        case 'bar':
            return (dx_mval(dx_m($el, 'barPr'), 'pos', 'bot') === 'top' ? '\overline' : '\underline') . dx_brace($k('e'));
        case 'groupChr':
            $pr = dx_m($el, 'groupChrPr');
            $chr = dx_mval($pr, 'chr', '⏟');
            $pos = dx_mval($pr, 'pos', 'bot');
            if ($chr === '→' || $chr === '⟶') return '\xrightarrow' . dx_brace($k('e'));
            return ($chr === '⏞' || $pos === 'top' ? '\overbrace' : '\underbrace') . dx_brace($k('e'));
        case 'borderBox': return '\boxed' . dx_brace($k('e'));
        case 'm':
            $rows = [];
            foreach ($el->childNodes as $mr) if ($mr instanceof DOMElement && $mr->localName === 'mr') {
                $cells = [];
                foreach ($mr->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'e') $cells[] = dx_omml($c);
                $rows[] = implode(' & ', $cells);
            }
            return '\begin{matrix} ' . implode(' \\\\ ', $rows) . ' \end{matrix}';
        case 'rPr': case 'ctrlPr': case 'fPr': case 'dPr': case 'radPr': case 'naryPr': case 'sSupPr': case 'sSubPr': case 'sSubSupPr': case 'accPr': case 'barPr': case 'funcPr':
        case 'limLowPr': case 'limUppPr': case 'eqArrPr': case 'mPr': case 'groupChrPr': case 'borderBoxPr': case 'boxPr': case 'sPrePr': case 'phantPr': case 'oMathParaPr':
            return '';
        default:
            return dx_mkids($el);
    }
}

function dx_delim(string $c, bool $mid = false): string
{
    if ($c === '') return '.';
    $m = ['{' => '\{', '}' => '\}', '|' => '|', '‖' => '\|', '⟨' => '\langle', '⟩' => '\rangle', '⌊' => '\lfloor', '⌋' => '\rfloor', '⌈' => '\lceil', '⌉' => '\rceil'];
    $r = $m[$c] ?? $c;
    return $mid ? ($c === '|' ? '\mid' : $r) : $r;
}

function dx_tidy_latex(string $s): string
{
    $s = preg_replace('/\{\s*\}(?=[_^])/', '{}', $s);
    $s = preg_replace('/\s{2,}/', ' ', $s);
    $s = preg_replace('/\{([A-Za-z0-9])\}(?=\^|_)/', '$1', $s);
    return trim($s);
}

/* ---------------- Đọc tài liệu ---------------- */
/**
 * Trả về ['lines' => [chuỗi có dấu đánh dấu], 'images' => n, 'mathtype' => n, 'equations' => n]
 */
function docx_extract(string $path): array
{
    $files = dx_zip_read($path);
    $xml = $files['word/document.xml'] ?? null;
    if (!$xml) throw new RuntimeException('Không tìm thấy nội dung trong tệp Word.');
    $rels = [];
    if (!empty($files['word/_rels/document.xml.rels']) && preg_match_all('~<Relationship [^>]*Id="([^"]+)"[^>]*Target="([^"]+)"~', $files['word/_rels/document.xml.rels'], $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) $rels[$m[1]] = 'word/' . ltrim(str_replace('../', '', $m[2]), '/');
    }
    // Kiểu đánh số tự động (Câu 1., A., a)…)
    $numFmt = [];
    if (!empty($files['word/numbering.xml'])) {
        $nd = new DOMDocument();
        if (@$nd->loadXML($files['word/numbering.xml'], LIBXML_NONET)) {
            $abs = [];
            foreach ($nd->getElementsByTagNameNS('*', 'abstractNum') as $an) {
                $id = $an->getAttributeNS('*', 'abstractNumId') ?: $an->getAttribute('w:abstractNumId');
                foreach ($an->getElementsByTagNameNS('*', 'lvl') as $lv) {
                    $il = $lv->getAttribute('w:ilvl');
                    $fmt = ''; $txt = '';
                    foreach ($lv->childNodes as $c) if ($c instanceof DOMElement) {
                        if ($c->localName === 'numFmt') $fmt = $c->getAttribute('w:val');
                        if ($c->localName === 'lvlText') $txt = $c->getAttribute('w:val');
                    }
                    $abs[$id][$il] = [$fmt, $txt];
                }
            }
            foreach ($nd->getElementsByTagNameNS('*', 'num') as $nu) {
                $nid = $nu->getAttribute('w:numId');
                foreach ($nu->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'abstractNumId') $numFmt[$nid] = $abs[$c->getAttribute('w:val')] ?? [];
            }
        }
    }
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) throw new RuntimeException('Tệp Word bị lỗi, không đọc được.');
    $stats = ['images' => 0, 'mathtype' => 0, 'equations' => 0];
    $counters = [];
    $lines = [];
    $saved = [];
    $img = function (string $rid) use (&$saved, $rels, $files, &$stats): string {
        $target = $rels[$rid] ?? '';
        if ($target === '' || !isset($files[$target])) return '';
        if (isset($saved[$target])) return $saved[$target];
        $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
        if (in_array($ext, ['wmf', 'emf'], true)) return $saved[$target] = '';
        $p = save_image_bytes($files[$target], 'questions');
        if (!$p) return $saved[$target] = '';
        $stats['images']++;
        return $saved[$target] = ' ![hình](' . $p . ') ';
    };
    $runText = function (DOMElement $r) use ($img, &$stats): string {
        $t = '';
        foreach ($r->childNodes as $c) {
            if (!$c instanceof DOMElement) continue;
            switch ($c->localName) {
                case 't': $t .= $c->textContent; break;
                case 'tab': $t .= "\t"; break;
                case 'br': case 'cr': $t .= "\n"; break;
                case 'drawing':
                    foreach ($c->getElementsByTagNameNS('*', 'blip') as $b) { $rid = $b->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed'); $t .= $img($rid); }
                    break;
                case 'object': case 'pict':
                    $isEq = (bool)preg_match('/Equation|MathType/i', $c->ownerDocument->saveXML($c));
                    if ($isEq) { $stats['mathtype']++; $t .= ' [công thức MathType] '; break; }
                    foreach ($c->getElementsByTagNameNS('*', 'imagedata') as $b) { $rid = $b->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id'); $t .= $img($rid); }
                    break;
                case 'sym': $t .= html_entity_decode('&#x' . ($c->getAttribute('w:char') ?: '20') . ';', ENT_QUOTES, 'UTF-8'); break;
            }
        }
        return $t;
    };
    $runFlags = function (DOMElement $r): array {
        $mark = false; $bold = false;
        $rp = null;
        foreach ($r->childNodes as $c) if ($c instanceof DOMElement && $c->localName === 'rPr') $rp = $c;
        if ($rp) foreach ($rp->childNodes as $c) {
            if (!$c instanceof DOMElement) continue;
            $v = strtolower($c->getAttribute('w:val'));
            if ($c->localName === 'u' && $v !== 'none' && $v !== '') $mark = true;
            if ($c->localName === 'u' && $v === '') $mark = true;
            if ($c->localName === 'highlight' && $v !== 'none' && $v !== '') $mark = true;
            if ($c->localName === 'shd') { $f = strtolower($c->getAttribute('w:fill')); if ($f !== '' && $f !== 'auto' && $f !== 'ffffff') $mark = true; }
            if ($c->localName === 'color' && preg_match('/^[0-9a-f]{6}$/', $v)) {
                $rgb = array_map('hexdec', str_split($v, 2));
                if (max($rgb) - min($rgb) > 70) $mark = true; // chữ có màu (đỏ, xanh…), không tính đen / xám
            }
            if ($c->localName === 'b' && $v !== '0' && $v !== 'false') $bold = true;
        }
        return [$mark, $bold];
    };
    $para = function (DOMElement $p) use (&$para, $runText, $runFlags, &$stats, &$counters, $numFmt): string {
        $out = '';
        // Số thứ tự tự động của Word
        foreach ($p->getElementsByTagNameNS('*', 'numPr') as $np) {
            $nid = ''; $il = '0';
            foreach ($np->childNodes as $c) if ($c instanceof DOMElement) { if ($c->localName === 'numId') $nid = $c->getAttribute('w:val'); if ($c->localName === 'ilvl') $il = $c->getAttribute('w:val'); }
            if ($nid !== '' && $nid !== '0' && isset($numFmt[$nid][$il])) {
                [$fmt, $txt] = $numFmt[$nid][$il];
                $counters[$nid][$il] = ($counters[$nid][$il] ?? 0) + 1;
                foreach (array_keys($counters[$nid]) as $k2) if ((int)$k2 > (int)$il) unset($counters[$nid][$k2]);
                $n = $counters[$nid][$il];
                $label = match ($fmt) { 'upperLetter' => chr(64 + min(26, $n)), 'lowerLetter' => chr(96 + min(26, $n)), 'decimal', 'decimalZero' => (string)$n, 'upperRoman' => dx_roman($n), 'lowerRoman' => strtolower(dx_roman($n)), default => '' };
                if ($label !== '') $out .= preg_replace('/%\d/', $label, $txt ?: '%1.') . ' ';
            }
            break;
        }
        $walk = function (DOMElement $node) use (&$walk, $runText, $runFlags, &$out, &$stats) {
            foreach ($node->childNodes as $c) {
                if (!$c instanceof DOMElement) continue;
                $ln = $c->localName;
                if ($ln === 'r') {
                    $t = $runText($c);
                    if ($t === '') continue;
                    [$mk, $b] = $runFlags($c);
                    if (trim($t) === '') { $out .= $t; continue; }
                    $out .= ($mk ? DX_MARK_ON : '') . ($b ? DX_BOLD_ON : '') . $t . ($b ? DX_BOLD_OFF : '') . ($mk ? DX_MARK_OFF : '');
                } elseif ($ln === 'oMath' || $ln === 'oMathPara') {
                    $stats['equations']++;
                    $tex = dx_tidy_latex(dx_omml($c));
                    if ($tex !== '') $out .= ' $' . $tex . '$ ';
                } elseif (in_array($ln, ['hyperlink', 'ins', 'smartTag', 'fldSimple', 'sdt', 'sdtContent', 'customXml'], true)) {
                    $walk($c);
                }
            }
        };
        $walk($p);
        return $out;
    };
    $body = $doc->getElementsByTagNameNS('*', 'body')->item(0);
    $blocks = function (DOMElement $node) use (&$blocks, $para, &$lines) {
        foreach ($node->childNodes as $c) {
            if (!$c instanceof DOMElement) continue;
            if ($c->localName === 'p') { foreach (explode("\n", $para($c)) as $ln) $lines[] = $ln; }
            elseif ($c->localName === 'tbl') {
                foreach ($c->childNodes as $tr) {
                    if (!$tr instanceof DOMElement || $tr->localName !== 'tr') continue;
                    $cells = [];
                    foreach ($tr->childNodes as $tc) {
                        if (!$tc instanceof DOMElement || $tc->localName !== 'tc') continue;
                        $ps = [];
                        foreach ($tc->childNodes as $pp) if ($pp instanceof DOMElement && $pp->localName === 'p') $ps[] = trim($para($pp));
                        $cells[] = trim(implode(' ', array_filter($ps, fn($x) => $x !== '')));
                    }
                    $lines[] = implode("\t", $cells);
                }
            } elseif (in_array($c->localName, ['sdt', 'sdtContent', 'customXml'], true)) $blocks($c);
        }
    };
    if ($body) $blocks($body);
    return ['lines' => $lines] + $stats;
}

function dx_roman(int $n): string
{
    $r = '';
    foreach (['X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $s => $v) while ($n >= $v) { $r .= $s; $n -= $v; }
    return $r;
}
