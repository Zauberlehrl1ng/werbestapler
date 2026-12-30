<?php
// Handles the form: art=buchen orders the subscription, anything else asks for a call back.
// Sends it by mail. Stores nothing except a daily count against flooding.
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');

const AN = 'kontakt@werbestapler.de';
const MAX_PRO_TAG = 40;
const STAND = 'Dezember 2026';    // date of the terms, see agb.html


function antwort(int $code, array $daten): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}

function feld(string $n, int $max): string {
    $v = $_POST[$n] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = preg_replace('/\p{C}+/u', ' ', $v);
    return mb_substr(trim($v), 0, $max);
}

function zuViele(): bool {
    $h = @fopen(sys_get_temp_dir() . '/werbestapler-anfragen', 'c+');
    if (!$h || !flock($h, LOCK_EX)) return false;
    [$tag, $n] = explode(' ', (stream_get_contents($h) ?: '') . ' 0 0');
    $n = $tag === date('Y-m-d') ? (int) $n + 1 : 1;
    rewind($h); ftruncate($h, 0); fwrite($h, date('Y-m-d') . " $n"); fclose($h);
    return $n > MAX_PRO_TAG;
}

function senden(string $an, string $betreff, string $text, string $antwortAn = ''): void {
    $k = ['From: ' . ($an === AN ? 'WerbeStapler Website' : 'WerbeStapler') . ' <' . AN . '>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=utf-8', 'Content-Transfer-Encoding: base64'];
    if ($antwortAn !== '') $k[] = "Reply-To: $antwortAn";
    $b = mb_encode_mimeheader($betreff, 'UTF-8', 'B');
    if (!mail($an, $b, chunk_split(base64_encode($text)), implode("\r\n", $k), '-f' . AN)) throw new RuntimeException('mail');
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /#anfrage', true, 303); exit; }
    // Bots fill in the hidden field: pretend it worked.
    if (feld('webseite', 100) !== '') antwort(200, ['ok' => true]);

    $firma = feld('firma', 100); $tel = feld('telefon', 40); $mail = feld('email', 120); $buchen = feld('art', 10) === 'buchen';
    $f = [];
    if ($firma === '') $f['firma'] = 'Bitte geben Sie Ihre Firma an.';
    if (strlen(preg_replace('/\D/', '', $tel)) < 6) $f['telefon'] = $tel === '' ? 'Unter welcher Nummer erreiche ich Sie?' : 'Die Nummer scheint zu kurz zu sein.';
    if ($buchen && !filter_var($mail, FILTER_VALIDATE_EMAIL)) $f['email'] = $mail === '' ? 'Wohin darf ich Bestätigung und Rechnung schicken?' : 'Diese E-Mail-Adresse stimmt nicht.';
    if ($buchen && feld('agb', 5) !== 'ja') $f['agb'] = 'Bitte bestätigen Sie die AGB.';
    if ($f) antwort(422, ['fehler' => $f]);
    if (zuViele()) throw new RuntimeException('daily limit');

    $zeit = date('d.m.Y, H:i') . ' Uhr';
    if ($buchen) {
        senden(AN, "Buchung: $firma", "Neue Buchung: 300 € im Monat zzgl. USt.\n\nFirma: $firma\nTelefon: $tel\nE-Mail: $mail\nEingang: $zeit\n"
            . "AGB: bestätigt, Stand " . STAND . "\n\nDer Vertrag kommt erst zustande, wenn du die Buchung bis zum " . date('d.m.Y', time() + 7 * 86400) . " per E-Mail bestätigst.\n", $mail);
        // The company name is left out here, so the form cannot be used to send other people's text to strangers.
        try { senden($mail, 'Ihre Buchung bei WerbeStapler ist eingegangen', "Guten Tag,\n\nvielen Dank, Ihre Buchung ist am $zeit eingegangen:\n\n"
            . "Betreuung Ihrer Anzeigen bei Google und Bing\n300,00 € im Monat zuzüglich 57,00 € Umsatzsteuer, zusammen 357,00 €\n"
            . "Monatlich kündbar, Zahlung monatlich im Voraus auf Rechnung. Ihr Werbebudget zahlen Sie direkt an Google und Microsoft.\n\n"
            . "Ich sehe mir Ihre Firma an und melde mich bei Ihnen. Der Vertrag kommt zustande, wenn ich Ihre Buchung innerhalb von sieben Tagen per E-Mail bestätige.\n\n"
            . "Danach erhalten Sie die Rechnung für den ersten Monat. Sobald sie bezahlt ist, fange ich an.\n\n"
            . "AGB (Stand " . STAND . "):\nhttps://werbestapler.de/agb.html\n\n"
            . "Sie haben nichts gebucht? Dann genügt eine kurze Antwort auf diese E-Mail.\n\n"
            . "Mit freundlichen Grüßen\nMarlon Gomoll\n\nWerbeStapler\nStralauer Platz 34, 10243 Berlin\nkontakt@werbestapler.de\n", AN);
        } catch (RuntimeException $e) { error_log('anfrage.php: confirmation to customer failed'); }   // the order itself has arrived
    } else {
        senden(AN, "Anfrage: $firma", "Bitte zurückrufen.\n\nFirma: $firma\nTelefon: $tel\nEingang: $zeit\n");
    }
    antwort(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('anfrage.php: ' . $e->getMessage());
    antwort(500, ['fehler' => ['allgemein' => 'Das hat leider nicht geklappt. Bitte schreiben Sie an ' . AN . '.']]);
}
