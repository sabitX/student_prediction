<?php
// ── Branded email layout ────────────────────────────────────────────────
// Every SPTS email is described once as a small array and sent as both a
// designed HTML version and a plain-text version (multipart/alternative),
// so mail apps that can't show HTML still get the full message. send_mail()
// in mailer.php accepts such an array in place of a plain-text body.
//
//   [
//     'preheader'  => 'One line shown after the subject in the inbox list',
//     'heading'    => 'Your password has been reset',
//     'greeting'   => 'Hello Jayed,',
//     'paragraphs' => ['First paragraph.', ...],
//     'alert'      => ['tone' => 'warning'|'critical'|'info', 'title' => '...', 'items' => ['...']],
//     'details'    => [['Email', 'a@b.c'], ['Temporary password', 'Xk7#', true /* code-style */]],
//     'lead'       => ['Paragraphs between the details and the buttons.'],
//     'buttons'    => [['label' => 'Sign in to SPTS', 'url' => '...', 'text' => 'Sign in here', 'style' => 'secondary']],
//     'after'      => ['Paragraphs after the buttons.'],
//     'note'       => 'Small print, e.g. "If you didn\'t ask for this..."',
//   ]
//
// Email HTML is old-fashioned on purpose: tables for layout and inline
// styles, because Gmail, Outlook and phone mail apps ignore most modern CSS.
// The Nilai logo travels inside the email (Content-ID "spts-logo"), so it
// shows even where a mail app blocks images from the web.

const MAIL_LOGO_CID = 'spts-logo';

function mail_logo_file() {
    return __DIR__ . '/../assets/images/nilai_logo_nav.png';
}

// Plain-text version: the same content in reading order.
function mail_render_text(array $m) {
    $out = [];
    if (!empty($m['greeting'])) $out[] = $m['greeting'];
    foreach ($m['paragraphs'] ?? [] as $p) $out[] = $p;
    if (!empty($m['alert'])) {
        $block = !empty($m['alert']['title']) ? $m['alert']['title'] . "\n" : '';
        $block .= implode("\n", array_map(fn($i) => '  - ' . $i, $m['alert']['items'] ?? []));
        $out[] = rtrim($block);
    }
    if (!empty($m['details'])) {
        $out[] = implode("\n", array_map(fn($d) => $d[0] . ': ' . $d[1], $m['details']));
    }
    foreach ($m['lead'] ?? [] as $p) $out[] = $p;
    if (!empty($m['buttons'])) {
        $out[] = implode("\n", array_map(fn($b) => ($b['text'] ?? $b['label']) . ': ' . $b['url'], $m['buttons']));
    }
    foreach ($m['after'] ?? [] as $p) $out[] = $p;
    if (!empty($m['note'])) $out[] = $m['note'];
    $out[] = '— SPTS, Nilai University';
    return implode("\n\n", $out);
}

// HTML version. $logo_src: 'cid:spts-logo' when sent; a data: URI or a
// file path for previews.
function mail_render_html(array $m, $logo_src = 'cid:' . MAIL_LOGO_CID) {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $p_style = $font . 'margin:0 0 16px;font-size:15px;line-height:1.6;color:#334155;';
    $para = fn($text) => '<p style="' . $p_style . '">' . nl2br($e($text)) . '</p>';

    $tones = [
        'warning'  => ['#FBF0DC', '#F0DDB4', '#8A5508', '#6B4206'],
        'critical' => ['#F9E5E5', '#EECACA', '#9B2C2C', '#7A2222'],
        'info'     => ['#EAF4F4', '#CDE5E5', '#0D5F63', '#134E4A'],
    ];

    $body = '';
    if (!empty($m['heading'])) {
        $body .= '<h1 style="' . $font . 'margin:0 0 20px;font-size:22px;line-height:1.3;font-weight:700;color:#1A3A5C;">' . $e($m['heading']) . '</h1>';
    }
    if (!empty($m['greeting'])) $body .= $para($m['greeting']);
    foreach ($m['paragraphs'] ?? [] as $p) $body .= $para($p);

    if (!empty($m['alert'])) {
        [$bg, $border, $title_c, $text_c] = $tones[$m['alert']['tone'] ?? 'warning'] ?? $tones['warning'];
        $items = '';
        foreach ($m['alert']['items'] ?? [] as $i) {
            $items .= '<tr><td valign="top" style="' . $font . 'padding:3px 8px 3px 0;font-size:15px;line-height:1.5;color:' . $title_c . ';">&#8226;</td>'
                    . '<td style="' . $font . 'padding:3px 0;font-size:15px;line-height:1.5;color:' . $text_c . ';">' . $e($i) . '</td></tr>';
        }
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px;border-collapse:separate;">'
               . '<tr><td style="background:' . $bg . ';border:1px solid ' . $border . ';border-radius:10px;padding:16px 18px;">'
               . (!empty($m['alert']['title']) ? '<p style="' . $font . 'margin:0 0 8px;font-size:15px;font-weight:700;color:' . $title_c . ';">' . $e($m['alert']['title']) . '</p>' : '')
               . ($items ? '<table role="presentation" cellpadding="0" cellspacing="0" border="0">' . $items . '</table>' : '')
               . '</td></tr></table>';
    }

    if (!empty($m['details'])) {
        $rows = '';
        $last = count($m['details']) - 1;
        foreach (array_values($m['details']) as $n => $d) {
            $code  = !empty($d[2]);
            $value = $code
                ? '<span style="font-family:Consolas,\'Courier New\',monospace;font-size:16px;font-weight:700;letter-spacing:1px;color:#1A3A5C;background:#FFFFFF;border:1px solid #DCE3EB;border-radius:6px;padding:3px 8px;">' . $e($d[1]) . '</span>'
                : '<span style="' . $font . 'font-size:15px;font-weight:600;color:#1A3A5C;">' . $e($d[1]) . '</span>';
            $line = $n < $last ? 'border-bottom:1px solid #E2E8F0;' : '';
            $rows .= '<tr><td style="' . $font . $line . 'padding:10px 0;font-size:13px;color:#55606B;width:42%;" valign="middle">' . $e($d[0]) . '</td>'
                   . '<td style="' . $line . 'padding:10px 0;" valign="middle">' . $value . '</td></tr>';
        }
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 22px;border-collapse:separate;">'
               . '<tr><td style="background:#F4F6F8;border:1px solid #E2E8F0;border-radius:10px;padding:6px 18px;">'
               . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table>'
               . '</td></tr></table>';
    }

    foreach ($m['lead'] ?? [] as $p) $body .= $para($p);

    if (!empty($m['buttons'])) {
        $cells = '';
        // Each button in an inline-block box, so on a phone a second button
        // moves to its own line instead of squeezing both labels.
        foreach ($m['buttons'] as $b) {
            $primary = ($b['style'] ?? 'primary') !== 'secondary';
            $cells .= '<div style="display:inline-block;margin:0 10px 10px 0;vertical-align:top;">'
                    . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
                    . '<td align="center" bgcolor="' . ($primary ? '#0D7377' : '#FFFFFF') . '" style="border-radius:8px;' . ($primary ? '' : 'border:1px solid #0D7377;') . '">'
                    . '<a href="' . $e($b['url']) . '" target="_blank" style="' . $font . 'display:inline-block;padding:12px 22px;font-size:15px;font-weight:700;line-height:1.2;white-space:nowrap;text-decoration:none;border-radius:8px;color:' . ($primary ? '#FFFFFF' : '#0D7377') . ';">'
                    . $e($b['label']) . '</a></td></tr></table></div>';
        }
        $body .= '<div style="margin:4px 0 14px;">' . $cells . '</div>';
    }

    foreach ($m['after'] ?? [] as $p) $body .= $para($p);
    if (!empty($m['note'])) {
        $body .= '<p style="' . $font . 'margin:0 0 16px;font-size:13px;line-height:1.6;color:#55606B;">' . nl2br($e($m['note'])) . '</p>';
    }
    $body .= '<p style="' . $font . 'margin:24px 0 0;font-size:15px;line-height:1.6;color:#334155;">— SPTS, Nilai University</p>';

    $link = fn($label, $path) => '<a href="' . $e(app_url($path)) . '" target="_blank" style="color:#1A3A5C;font-weight:700;text-decoration:none;">' . $label . '</a>';
    $footer = '<p style="' . $font . 'margin:0 0 6px;font-size:12px;line-height:1.6;color:#55606B;">&copy; 2026 Nilai University. All rights reserved.<br>'
            . 'Department of Computing and Data Sciences &middot; EC2320 Summative Project</p>'
            . '<p style="' . $font . 'margin:0 0 10px;font-size:12px;line-height:1.6;">'
            . $link('Support', '/auth/contact_admin.php') . ' &nbsp;&middot;&nbsp; '
            . $link('Privacy Policy', '/auth/privacy.php') . ' &nbsp;&middot;&nbsp; '
            . $link('Terms of Use', '/auth/terms.php') . '</p>'
            . '<p style="' . $font . 'margin:0;font-size:12px;line-height:1.6;color:#55606B;">You are receiving this email because you have, or asked for, an account on SPTS. Please don\'t reply to it; use Support instead.</p>';

    $pre = $m['preheader'] ?? ($m['paragraphs'][0] ?? '');
    $title = $m['heading'] ?? 'SPTS';

    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
         . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
         . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
         . '<title>' . $e($title) . '</title></head>'
         . '<body style="margin:0;padding:0;background:#E6E8E2;">'
         . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">' . $e($pre) . '</div>'
         . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#E6E8E2;">'
         . '<tr><td align="center" style="padding:28px 12px;">'
         . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;border-collapse:separate;">'
         // Header: logo on a white plate, then SPTS, on the navy band.
         . '<tr><td style="background:#1A3A5C;border-radius:14px 14px 0 0;padding:18px 26px;">'
         . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
         . '<td style="background:#FFFFFF;border-radius:6px;padding:5px 9px;"><img src="' . $e($logo_src) . '" width="62" height="28" alt="Nilai University" style="display:block;border:0;width:62px;height:28px;"></td>'
         . '<td style="padding:0 0 0 14px;"><span style="' . $font . 'display:block;font-size:18px;font-weight:800;letter-spacing:0.5px;color:#FFFFFF;line-height:1.1;">SPTS</span>'
         . '<span style="' . $font . 'display:block;font-size:12px;font-weight:600;color:#CBD5E1;line-height:1.4;">Student Performance Tracking</span></td>'
         . '</tr></table></td></tr>'
         // Thin teal rule under the header, as on the home page's top bar.
         . '<tr><td style="background:#0D7377;height:3px;line-height:3px;font-size:0;">&nbsp;</td></tr>'
         // Message card.
         . '<tr><td style="background:#FFFFFF;border:1px solid #DCDFD7;border-top:0;border-radius:0 0 14px 14px;padding:30px 28px 28px;">' . $body . '</td></tr>'
         // Footer.
         . '<tr><td align="center" style="padding:22px 16px 8px;">' . $footer . '</td></tr>'
         . '</table></td></tr></table></body></html>';
}
?>
