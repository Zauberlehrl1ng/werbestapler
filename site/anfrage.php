<?php
// Sends the request form by mail. Stores nothing except a daily count against flooding.
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');

const AN = 'kontakt@werbestapler.de';
const WERTE = ['unter 10.000 €', '10.000 bis 50.000 €', 'über 50.000 €'];
const ZEITEN = ['vormittags', 'nachmittags'];
const MAX_PRO_TAG = 40;

function antwort(int $code, array $daten): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}

function feld(string $n, int $max, bool $zeilen = false): string {
    $v = $_POST[$n] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = $zeilen ? preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $v)) : preg_replace('/\p{C}+/u', ' ', $v);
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

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /#anfrage', true, 303); exit; }
    // Bots fill in the hidden field: pretend it worked.
    if (feld('webseite', 100) !== '') antwort(200, ['ok' => true]);

    $was = feld('was', 1000, true); $name = feld('name', 80); $firma = feld('firma', 100);
    $tel = feld('telefon', 40); $mail = feld('email', 120);
    $wert = in_array(feld('wert', 40), WERTE, true) ? feld('wert', 40) : '-';
    $zeit = in_array(feld('zeit', 20), ZEITEN, true) ? feld('zeit', 20) : '-';

    $f = [];
    if ($was === '') $f['was'] = 'Bitte schreiben Sie kurz, was Sie verkaufen.';
    if ($name === '') $f['name'] = 'Bitte geben Sie Ihren Namen an.';
    if ($tel !== '' && strlen(preg_replace('/\D/', '', $tel)) < 6) $f['telefon'] = 'Die Nummer scheint zu kurz zu sein.';
    if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) $f['email'] = 'Diese E-Mail-Adresse stimmt nicht.';
    if ($tel === '' && $mail === '') $f['telefon'] = 'Bitte geben Sie Telefon oder E-Mail an.';
    if ($f) antwort(422, ['fehler' => $f]);
    if (zuViele()) throw new RuntimeException('daily limit');

    $text = "Verkauft: $was\nWert pro Verkauf: $wert\n\nName: $name\nFirma: " . ($firma ?: '-')
        . "\nTelefon: " . ($tel ?: '-') . "\nE-Mail: " . ($mail ?: '-') . "\nErreichbar: $zeit\n";
    $k = ['From: WerbeStapler Website <' . AN . '>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=utf-8', 'Content-Transfer-Encoding: base64'];
    if ($mail !== '') $k[] = "Reply-To: $mail";
    $betreff = mb_encode_mimeheader('Anfrage: ' . ($firma ?: $name), 'UTF-8', 'B');
    if (!mail(AN, $betreff, chunk_split(base64_encode($text)), implode("\r\n", $k), '-f' . AN)) throw new RuntimeException('mail');
    antwort(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('anfrage.php: ' . $e->getMessage());
    antwort(500, ['fehler' => ['allgemein' => 'Das hat leider nicht geklappt. Bitte schreiben Sie an ' . AN . '.']]);
}
