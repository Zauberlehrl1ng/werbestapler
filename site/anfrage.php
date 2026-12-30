<?php
// Sends the request form by mail. Stores nothing except a daily count against flooding.
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');

const AN = 'kontakt@werbestapler.de';
const MAX_PRO_TAG = 40;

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

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /#anfrage', true, 303); exit; }
    // Bots fill in the hidden field: pretend it worked.
    if (feld('webseite', 100) !== '') antwort(200, ['ok' => true]);

    $firma = feld('firma', 100); $tel = feld('telefon', 40);
    $f = [];
    if ($firma === '') $f['firma'] = 'Bitte geben Sie Ihre Firma an.';
    if (strlen(preg_replace('/\D/', '', $tel)) < 6) $f['telefon'] = $tel === '' ? 'Unter welcher Nummer erreiche ich Sie?' : 'Die Nummer scheint zu kurz zu sein.';
    if ($f) antwort(422, ['fehler' => $f]);
    if (zuViele()) throw new RuntimeException('daily limit');

    $text = "Firma: $firma\nTelefon: $tel\nEingang: " . date('d.m.Y, H:i') . " Uhr\n";
    $k = ['From: WerbeStapler Website <' . AN . '>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=utf-8', 'Content-Transfer-Encoding: base64'];
    $betreff = mb_encode_mimeheader('Anfrage: ' . $firma, 'UTF-8', 'B');
    if (!mail(AN, $betreff, chunk_split(base64_encode($text)), implode("\r\n", $k), '-f' . AN)) throw new RuntimeException('mail');
    antwort(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('anfrage.php: ' . $e->getMessage());
    antwort(500, ['fehler' => ['allgemein' => 'Das hat leider nicht geklappt. Bitte schreiben Sie an ' . AN . '.']]);
}
