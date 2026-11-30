<?php
// ── Minimal PDF writer (text tables) ────────────────────────────────────
// Used for the monthly audit-log archive (includes/audit_archive.php). The
// server has no Composer, so this writes a plain PDF 1.4 by hand: the
// built-in Helvetica and Courier fonts (WinAnsi encoding, so no font files
// are embedded), A4 landscape, a title, then a table in Courier whose cells
// wrap within fixed column widths. A printable record, not a general PDF
// library: no images, no colour beyond grey rules.

// UTF-8 → the single-byte WinAnsi set the built-in fonts use. Arrows have
// no WinAnsi character, so they become ASCII; anything else unknown is
// dropped rather than breaking the file.
function pdf_winansi($s) {
    $s = strtr((string)$s, ['→' => '->', '←' => '<-', "\t" => ' ', "\r" => '', "\n" => ' ']);
    $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
    return $out === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $out;
}

// Escapes a WinAnsi string for a PDF literal string ( ... ).
function pdf_escape($s) {
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
}

// Builds the whole document and returns its bytes.
//   $columns: [heading => width in characters]; the last one may be wide.
//   $rows:    list of arrays of cell text, in column order.
function pdf_table_document($title, $subtitle, array $columns, array $rows) {
    $W = 842; $H = 595;                 // A4 landscape, points
    $left = 36; $top = $H - 40; $bottom = 46;
    $size = 7.5; $lead = 10;            // Courier: every character is 0.6 em wide
    $gap = 2;                           // spaces between columns

    $widths = array_values($columns);
    $line_of = function (array $cells) use ($widths, $gap) {
        $out = '';
        foreach ($cells as $i => $text) {
            $out .= str_pad($text, $widths[$i] + ($i < count($widths) - 1 ? $gap : 0));
        }
        return rtrim($out);
    };
    $header = $line_of(array_map('pdf_winansi', array_keys($columns)));

    // Each row becomes one or more printed lines (cells wrap in their column).
    $blocks = [];
    foreach ($rows as $row) {
        $wrapped = [];
        foreach ($widths as $i => $w) {
            $text = pdf_winansi($row[$i] ?? '');
            $wrapped[$i] = $text === '' ? [''] : explode("\n", wordwrap($text, $w, "\n", true));
        }
        $height = max(array_map('count', $wrapped));
        $lines = [];
        for ($k = 0; $k < $height; $k++) {
            $lines[] = $line_of(array_map(fn($col) => $col[$k] ?? '', $wrapped));
        }
        $blocks[] = $lines;
    }

    // Pages: a row isn't split across pages unless it is taller than a page.
    $first_line_y = $top - 44;
    $per_page = (int)floor(($first_line_y - $bottom) / $lead) + 1;
    $pages = [[]];
    foreach ($blocks as $lines) {
        $current = count(end($pages));
        if ($current > 0 && $current + count($lines) > $per_page && count($lines) <= $per_page) {
            $pages[] = [];
        }
        foreach ($lines as $line) {
            if (count(end($pages)) >= $per_page) $pages[] = [];
            $pages[count($pages) - 1][] = $line;
        }
        // A thin gap between rows: an empty line, unless at a page top.
        if (count(end($pages)) > 0 && count(end($pages)) < $per_page) {
            $pages[count($pages) - 1][] = '';
        }
    }

    $text = fn($font, $pt, $x, $y, $s) => sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $pt, $x, $y, pdf_escape($s));
    $total = count($pages);
    $contents = [];
    foreach ($pages as $n => $lines) {
        $c  = $text('F1', 14, $left, $top, pdf_winansi($title));
        $c .= $text('F2', 9, $left, $top - 15, pdf_winansi($subtitle));
        $c .= $text('F4', $size, $left, $top - 34, $header);
        $c .= sprintf("0.6 G 0.5 w %.2F %.2F m %.2F %.2F l S\n", $left, $top - 38, $W - $left, $top - 38);
        $y = $first_line_y;
        foreach ($lines as $line) {
            if ($line !== '') $c .= $text('F3', $size, $left, $y, $line);
            $y -= $lead;
        }
        $c .= sprintf("0.8 G 0.5 w %.2F %.2F m %.2F %.2F l S\n", $left, $bottom - 14, $W - $left, $bottom - 14);
        $c .= $text('F2', 7.5, $left, $bottom - 26, pdf_winansi("Page " . ($n + 1) . " of $total"));
        $contents[] = $c;
    }

    // Objects: 1 catalog, 2 page tree, 3–6 fonts, then a page + its content.
    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        3 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>",
        4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>",
        6 => "<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>",
    ];
    $kids = [];
    $next = 7;
    foreach ($contents as $c) {
        [$page, $content] = [$next++, $next++];
        $kids[] = "$page 0 R";
        $objects[$content] = "<< /Length " . strlen($c) . " >>\nstream\n$c\nendstream";
        $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $W $H] "
                        . "/Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R /F4 6 0 R >> >> /Contents $content 0 R >>";
    }
    $objects[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count " . count($kids) . " >>";
    ksort($objects);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= "$id 0 obj\n$body\nendobj\n";
    }
    $xref = strlen($pdf);
    $count = max(array_keys($objects)) + 1;
    $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
    for ($id = 1; $id < $count; $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
    }
    $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $pdf;
}
?>
