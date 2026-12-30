<?php
// Sends the request form by mail. GET ?tage returns the days on which a call can be booked.
// Stores nothing except a daily count against flooding.
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');

const AN = 'kontakt@werbestapler.de';
const MAX_PRO_TAG = 40;
// Bookable half days: label, start, end. A booking is a time window, not an exact time.
const FENSTER = ['vormittags' => ['9', '12'], 'nachmittags' => ['13', '17']];
const TAGE = 8;                 // how many days are offered, starting tomorrow
const FRUEHESTENS = '2027-01-04';
const GESPERRT = [];            // closed days, e.g. '2027-02-15'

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

// The next working days without public holidays in Berlin.
function tage(): array {
    $aus = [];
    $t = max(new DateTimeImmutable('tomorrow'), new DateTimeImmutable(FRUEHESTENS));
    for ($i = 0; $i < 60 && count($aus) < TAGE; $i++, $t = $t->modify('+1 day')) {
        if ((int) $t->format('N') < 6 && !in_array($t->format('Y-m-d'), GESPERRT, true) && !feiertag($t)) $aus[] = $t->format('Y-m-d');
    }
    return $aus;
}

function kalender(DateTimeImmutable $t, DateTimeImmutable $bis, string $titel, string $text): string {
    $e = fn($s) => str_replace(["\\", ';', ',', "\n"], ["\\\\", '\;', '\,', '\n'], $s);
    $u = new DateTimeZone('UTC');
    $z = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//WerbeStapler//Termin//DE', 'BEGIN:VEVENT',
        'UID:' . bin2hex(random_bytes(10)) . '@werbestapler.de', 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $t->setTimezone($u)->format('Ymd\THis\Z'), 'DTEND:' . $bis->setTimezone($u)->format('Ymd\THis\Z'),
        'SUMMARY:' . $e($titel), 'DESCRIPTION:' . $e($text), 'END:VEVENT', 'END:VCALENDAR'];
    $aus = '';                        // lines may be at most 75 bytes long
    foreach ($z as $l) {
        $aus .= mb_strcut($l, 0, 73, 'UTF-8');
        for ($p = strlen(mb_strcut($l, 0, 73, 'UTF-8')); $p < strlen($l); $p += strlen($s)) { $s = mb_strcut($l, $p, 72, 'UTF-8'); $aus .= "\r\n $s"; }
        $aus .= "\r\n";
    }
    return $aus;
}

function senden(string $betreff, string $text, ?string $ics): bool {
    $k = ['From: ' . mb_encode_mimeheader('WerbeStapler Website', 'UTF-8') . ' <' . AN . '>', 'MIME-Version: 1.0'];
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

try {
    if (isset($_GET['tage'])) antwort(200, ['tage' => tage()]);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /#anfrage', true, 303); exit; }
    // Bots fill in the hidden field: pretend it worked.
    if (feld('webseite', 100) !== '') antwort(200, ['ok' => true]);

    $firma = feld('firma', 100); $tel = feld('telefon', 40); $tag = feld('tag', 10); $fenster = feld('fenster', 20);
    $f = [];
    if ($firma === '') $f['firma'] = 'Bitte geben Sie Ihre Firma an.';
    if (strlen(preg_replace('/\D/', '', $tel)) < 6) $f['telefon'] = $tel === '' ? 'Unter welcher Nummer erreiche ich Sie?' : 'Die Nummer scheint zu kurz zu sein.';
    if (feld('art', 10) !== 'termin') $tag = $fenster = '';
    elseif (!in_array($tag, tage(), true) || !isset(FENSTER[$fenster])) $f['termin'] = 'Bitte wählen Sie Tag und Tageszeit.';
    if ($f) antwort(422, ['fehler' => $f]);
    if (zuViele()) throw new RuntimeException('daily limit');

    $wann = ''; $ics = null;
    if ($tag !== '') {
        [$von, $bis] = FENSTER[$fenster];
        $a = new DateTimeImmutable("$tag $von:00");
        $wann = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr'][(int) $a->format('N')] . ', ' . $a->format('d.m.') . " $fenster ($von bis $bis Uhr)";
        $ics = kalender($a, new DateTimeImmutable("$tag $bis:00"), "$firma anrufen", "Telefon: $tel");
    }
    $text = ($wann !== '' ? "Gebuchter Anruf: $wann\n\n" : "Bitte zurückrufen, kein fester Termin.\n\n") . "Firma: $firma\nTelefon: $tel\nEingang: " . date('d.m.Y, H:i') . " Uhr\n";
    if (!senden($wann !== '' ? "Termin $wann: $firma" : "Anfrage: $firma", $text, $ics)) throw new RuntimeException('mail');
    antwort(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('anfrage.php: ' . $e->getMessage());
    antwort(500, ['fehler' => ['allgemein' => 'Das hat leider nicht geklappt. Bitte schreiben Sie an ' . AN . '.']]);
}
