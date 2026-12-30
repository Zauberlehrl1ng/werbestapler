<?php
// Books a call. GET ?frei returns the free times, POST books one or sends a message.
// Only the booked times are stored (no names, no numbers). The request itself goes out by mail.
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');

const AN = 'kontakt@werbestapler.de';
const ZEITEN = ['10:00', '10:30', '11:00', '11:30', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30'];
const WOCHENTAGE = [1, 2, 3, 4, 5];   // 1 = Monday
const TAGE = 8;                       // how many bookable days are offered
const VORLAUF_STUNDEN = 18;           // earliest booking from now
const FRUEHESTENS = '2027-01-04';
const GESPERRT = [];                  // closed days, e.g. '2027-02-15'
const MAX_PRO_TAG = 20;               // stops flooding

function speicher(): string { return getenv('TERMIN_DIR') ?: dirname(__DIR__, 2) . '/werbestapler-termine'; }

function feiertag(DateTimeImmutable $t): bool {
    if (in_array($t->format('m-d'), ['01-01', '03-08', '05-01', '10-03', '12-24', '12-25', '12-26', '12-31'], true)) return true;
    $j = (int) $t->format('Y');       // Easter Sunday (Gauss/Butcher)
    $a = $j % 19; $b = intdiv($j, 100); $c = $j % 100;
    $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
    $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $x = $h + $l - 7 * $m + 114;
    $o = new DateTimeImmutable(sprintf('%d-%02d-%02d', $j, intdiv($x, 31), $x % 31 + 1));
    foreach ([-2, 1, 39, 50] as $d) if ($o->modify("$d days")->format('Y-m-d') === $t->format('Y-m-d')) return true;
    return false;
}

function frei(array $belegt): array {
    $aus = [];
    $ab = new DateTimeImmutable('+' . VORLAUF_STUNDEN . ' hours');
    $tag = max(new DateTimeImmutable('today'), new DateTimeImmutable(FRUEHESTENS));
    for ($i = 0; $i < 60 && count($aus) < TAGE; $i++, $tag = $tag->modify('+1 day')) {
        $d = $tag->format('Y-m-d');
        if (!in_array((int) $tag->format('N'), WOCHENTAGE, true) || in_array($d, GESPERRT, true) || feiertag($tag)) continue;
        $z = array_values(array_filter(ZEITEN, fn($u) => new DateTimeImmutable("$d $u") >= $ab && !isset($belegt["$d $u"])));
        if ($z) $aus[$d] = $z;
    }
    return $aus;
}

function antwort(int $code, array $daten): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}

// Runs $f with the locked list of booked times and saves what it returns.
function mitListe(callable $f): mixed {
    $dir = speicher();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException('storage');
    $h = @fopen("$dir/termine.json", 'c+');
    if (!$h || !flock($h, LOCK_EX)) throw new RuntimeException('storage');
    try {
        $l = json_decode(stream_get_contents($h) ?: '', true) ?: ['belegt' => [], 'tag' => '', 'anzahl' => 0];
        $heute = date('Y-m-d');
        $l['belegt'] = array_filter($l['belegt'], fn($k) => $k >= $heute, ARRAY_FILTER_USE_KEY);
        if ($l['tag'] !== $heute) { $l['tag'] = $heute; $l['anzahl'] = 0; }
        $r = $f($l);
        rewind($h); ftruncate($h, 0); fwrite($h, json_encode($l)); fflush($h);
        return $r;
    } finally { flock($h, LOCK_UN); fclose($h); }
}

function feld(string $n, int $max, bool $zeilen = false): string {
    $v = $_POST[$n] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = $zeilen ? preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $v)) : preg_replace('/\p{C}+/u', ' ', $v);
    return mb_substr(trim($v), 0, $max);
}

function senden(string $betreff, string $text, string $antwortAn, ?string $ics): bool {
    $k = ['From: ' . mb_encode_mimeheader('WerbeStapler Website', 'UTF-8') . ' <' . AN . '>', 'MIME-Version: 1.0'];
    if ($antwortAn !== '') $k[] = "Reply-To: $antwortAn";
    $teil = "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text));
    if ($ics === null) {
        [$kopf, $rumpf] = explode("\r\n\r\n", $teil, 2);
        array_push($k, ...explode("\r\n", $kopf));
    } else {
        $g = 'ws' . bin2hex(random_bytes(12));
        $k[] = "Content-Type: multipart/mixed; boundary=\"$g\"";
        $rumpf = "--$g\r\n$teil\r\n--$g\r\nContent-Type: text/calendar; charset=utf-8; name=\"termin.ics\"\r\n"
            . "Content-Disposition: attachment; filename=\"termin.ics\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($ics)) . "\r\n--$g--\r\n";
    }
    return mail(AN, mb_encode_mimeheader($betreff, 'UTF-8', 'B'), $rumpf, implode("\r\n", $k), '-f' . AN);
}

function kalender(DateTimeImmutable $t, string $titel, string $text): string {
    $e = fn($s) => str_replace(["\\", ';', ',', "\n"], ["\\\\", '\;', '\,', '\n'], $s);
    $u = new DateTimeZone('UTC');
    $z = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//WerbeStapler//Termin//DE', 'BEGIN:VEVENT',
        'UID:' . bin2hex(random_bytes(10)) . '@werbestapler.de', 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $t->setTimezone($u)->format('Ymd\THis\Z'), 'DTEND:' . $t->modify('+30 minutes')->setTimezone($u)->format('Ymd\THis\Z'),
        'SUMMARY:' . $e($titel), 'DESCRIPTION:' . $e($text), 'END:VEVENT', 'END:VCALENDAR'];
    $aus = '';                        // lines may be at most 75 bytes long
    foreach ($z as $l) {
        $aus .= mb_strcut($l, 0, 73, 'UTF-8');
        for ($p = strlen(mb_strcut($l, 0, 73, 'UTF-8')); $p < strlen($l); $p += strlen($s)) { $s = mb_strcut($l, $p, 72, 'UTF-8'); $aus .= "\r\n $s"; }
        $aus .= "\r\n";
    }
    return $aus;
}

// Page behind the link in the mail that makes a time bookable again.
function freigeben(string $code): never {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    $weg = $_SERVER['REQUEST_METHOD'] === 'POST' ? mitListe(function (&$l) use ($code) {
        $k = array_search(hash('sha256', $code), $l['belegt'], true);
        if ($k === false) return false;
        unset($l['belegt'][$k]);
        return true;
    }) : null;
    $c = htmlspecialchars($code, ENT_QUOTES);
    $m = $weg === null ? "<p>Soll dieser Termin wieder buchbar sein?</p><form method=\"post\"><input type=\"hidden\" name=\"freigeben\" value=\"$c\"><button>Termin freigeben</button></form>"
        : ($weg ? '<p>Der Termin ist wieder frei. Bitte sagen Sie dem Kunden selbst Bescheid.</p>' : '<p>Dieser Termin ist bereits frei oder vorbei.</p>');
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="robots" content="noindex"><title>Termin freigeben</title><body style="font:18px/1.5 sans-serif;max-width:34em;margin:3em auto;padding:0 1em">' . $m;
    exit;
}

try {
    $code = $_POST['freigeben'] ?? $_GET['freigeben'] ?? null;
    if (is_string($code) && preg_match('/^[0-9a-f]{32}$/', $code)) freigeben($code);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') antwort(200, ['tage' => mitListe(fn(&$l) => frei($l['belegt']))]);

    $name = feld('name', 80); $firma = feld('firma', 100); $tel = feld('telefon', 40); $mail = feld('email', 120);
    $was = feld('was', 1000, true); $termin = feld('termin', 16);
    // Bots fill in the hidden field: pretend it worked.
    if (feld('webseite', 100) !== '') antwort(200, ['ok' => true]);
    $f = [];
    if ($name === '') $f['name'] = 'Bitte geben Sie Ihren Namen an.';
    if ($tel !== '' && strlen(preg_replace('/\D/', '', $tel)) < 6) $f['telefon'] = 'Die Nummer scheint zu kurz zu sein.';
    if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) $f['email'] = 'Diese E-Mail-Adresse stimmt nicht.';
    if ($termin !== '' && $tel === '') $f['telefon'] = 'Unter welcher Nummer soll ich anrufen?';
    if ($termin === '' && $tel === '' && $mail === '') $f['telefon'] = 'Bitte geben Sie Telefon oder E-Mail an.';
    if ($f) antwort(422, ['fehler' => $f]);

    $code = bin2hex(random_bytes(16));
    $stand = mitListe(function (&$l) use ($termin, $code) {
        if ($l['anzahl'] >= MAX_PRO_TAG) return 'voll';
        if ($termin !== '') {
            [$d, $u] = explode(' ', $termin . ' ');
            if (!in_array($u, frei($l['belegt'])[$d] ?? [], true)) return 'vergeben';
            $l['belegt'][$termin] = hash('sha256', $code);
        }
        $l['anzahl']++;
        return 'ok';
    });
    if ($stand === 'vergeben') antwort(409, ['fehler' => ['termin' => 'Dieser Termin wurde gerade vergeben. Bitte wählen Sie einen anderen.']]);
    if ($stand === 'voll') throw new RuntimeException('daily limit');

    $t = $termin === '' ? null : new DateTimeImmutable($termin);
    $wann = $t ? ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int) $t->format('N')] . ', ' . $t->format('d.m.Y, H:i') . ' Uhr' : '';
    $wer = $name . ($firma !== '' ? ", $firma" : '');
    $text = ($t ? "Neuer Termin: $wann\nSie rufen an.\n\n" : "Neue Anfrage ohne Termin. Bitte melden.\n\n")
        . "Name: $name\nFirma: " . ($firma ?: '-') . "\nTelefon: " . ($tel ?: '-') . "\nE-Mail: " . ($mail ?: '-') . "\n\nVerkauft: " . ($was ?: '-') . "\n";
    $extra = $t ? "\nPasst der Termin nicht? Kunden anrufen und die Zeit hier wieder freigeben:\nhttps://werbestapler.de/termin.php?freigeben=$code\n" : '';
    if (!senden($t ? "Termin $wann: $wer" : "Anfrage: $wer", $text . $extra, $mail, $t ? kalender($t, "Anruf: $wer", $text) : null)) {
        if ($t) mitListe(function (&$l) use ($termin) { unset($l['belegt'][$termin]); });
        throw new RuntimeException('mail');
    }
    antwort(200, ['ok' => true, 'termin' => $termin]);
} catch (Throwable $e) {
    error_log('termin.php: ' . $e->getMessage());
    antwort(500, ['fehler' => ['allgemein' => 'Das hat leider nicht geklappt. Bitte schreiben Sie an ' . AN . ' oder rufen Sie an: 030 75437405.']]);
}
