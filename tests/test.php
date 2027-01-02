<?php

declare(strict_types=1);

/**
 * Tests für AutoLicht: eine Gruppe mit Helligkeit und zwei Lampen, die die Helligkeit ignorieren.
 *
 *   php -d disable_functions=time,microtime tests/test.php
 */

require __DIR__ . '/Symcon.php';
require __DIR__ . '/../AutoLicht/module.php';

$fehler = 0;
$anzahl = 0;

function gleich($ist, $soll, string $text): void
{
    global $fehler, $anzahl;
    $anzahl++;
    if ($ist !== $soll) {
        $fehler++;
        echo 'FEHLER  ' . $text . ': ist ' . json_encode($ist, JSON_UNESCAPED_UNICODE) . ', soll ' . json_encode($soll, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

/**
 * $immer: Namen der Lampen mit "Helligkeit ignorieren"; null lässt das Feld ganz weg wie in alten Einstellungen.
 */
function aufbau(?array $immer, float $lux = 500.0, bool $mitLux = true): array
{
    Sym::neu((float) strtotime('2027-01-01 18:00:00'));
    $k = [];
    $lampen = [];
    foreach (['Decke', 'Spiegel', 'Radio'] as $n) {
        $k[$n] = Sym::knx($n, 0, 1, false);
        $k[$n . 'St'] = Sym::knx($n . 'St', 0, 1, false);
        $st = $k[$n . 'St'];
        Sym::$bus[$k[$n]] = fn (bool $an) => Sym::plane(Sym::$jetzt + 0.5, fn () => GetValue(Sym::wert($st)) === $an ?: Sym::telegramm($st, $an));
        $lampen[] = ['SchaltenID' => $k[$n], 'StatusID' => Sym::wert($st)] + ($immer === null ? [] : ['Immer' => in_array($n, $immer)]);
    }
    foreach (['Melder', 'Taste', 'Blau', 'Gruen', 'Rot'] as $n) {
        $k[$n] = Sym::knx($n, 0, 1, false);
    }
    $k['Lux'] = Sym::variable(VARIABLETYPE_FLOAT, 0, '', 'Lux', $lux);
    $k['M'] = Sym::objekt('Instanz', 0, 'AutoLicht');
    $m = Sym::$module[$k['M']] = new AutoLicht($k['M']);
    $m->Create();
    $m->eigenschaften = [
        'Lampen' => json_encode($lampen), 'DauerAn' => 30, 'Melder' => json_encode([['VariableID' => Sym::wert($k['Melder'])]]),
        'HelligkeitID' => $mitLux ? $k['Lux'] : 0, 'Schwelle' => 200.0, 'Tasten' => json_encode([['Name' => 'Taste 1', 'VariableID' => Sym::wert($k['Taste'])]]),
        'LedsJung' => json_encode([['BlauID' => $k['Blau'], 'GruenID' => $k['Gruen'], 'RotID' => $k['Rot']]])
    ] + $m->eigenschaften;
    $m->ApplyChanges();
    Sym::weiter(10);
    return $k;
}

function an(array $k): array
{
    return array_values(array_filter(['Decke', 'Spiegel', 'Radio'], fn ($n) => GetValue(Sym::wert($k[$n . 'St']))));
}

function melder(array $k, bool $an): void
{
    Sym::telegramm($k['Melder'], $an);
    Sym::weiter(2);
}

$wert = fn (array $k, string $ident) => GetValue(Sym::kind($k['M'], $ident));

// Hell: nur Spiegel und Radio, danach alles aus
$k = aufbau(['Spiegel', 'Radio']);
gleich(Sym::$module[$k['M']]->status, IS_ACTIVE, 'aktiv');
melder($k, true);
gleich(an($k), ['Spiegel', 'Radio'], 'hell: nur die Lampen ohne Helligkeit');
gleich($wert($k, 'Grund'), 'Auto an: Präsenz', 'Grund an');
// Es wird dunkel, während jemand da ist
Sym::setze($k['Lux'], 150.0);
Sym::weiter(2);
gleich(an($k), ['Decke', 'Spiegel', 'Radio'], 'wird dunkel: Decke kommt dazu');
$ab = count(Sym::$telegramme);
Sym::setze($k['Lux'], 300.0);
Sym::weiter(2);
Sym::setze($k['Lux'], 150.0);
Sym::weiter(2);
gleich(Sym::gesendet($ab), [], 'brennt schon alles: nichts senden');
melder($k, false);
gleich(an($k), [], 'niemand da: alles aus');
gleich($wert($k, 'Licht'), false, 'Licht aus');

// Dunkel: alles
$k = aufbau(['Spiegel', 'Radio'], 50.0);
melder($k, true);
gleich(an($k), ['Decke', 'Spiegel', 'Radio'], 'dunkel: alle an');
melder($k, false);
gleich(an($k), [], 'dunkel: alle aus');

// Modi gelten für alle Lampen
$k = aufbau(['Spiegel', 'Radio']);
melder($k, true);
Sym::telegramm($k['Taste'], true);
Sym::weiter(2);
gleich([an($k), $wert($k, 'Modus')], [[], 2], 'Taste: Aus');
melder($k, false);
melder($k, true);
gleich(an($k), [], 'Modus Aus: Melder ohne Wirkung');
Sym::telegramm($k['Taste'], false);
Sym::weiter(2);
gleich([an($k), $wert($k, 'Modus')], [['Decke', 'Spiegel', 'Radio'], 1], 'Taste: An, auch bei Helligkeit');
melder($k, false);
gleich(count(an($k)), 3, 'Modus An: bleibt ohne Präsenz an');
Sym::weiter(1801);
gleich([an($k), $wert($k, 'Modus')], [[], 0], 'nach 30 min Auto, niemand da: aus');

// Ohne das Feld (bisherige Einstellungen) und mit überall false: wie vor der Erweiterung
foreach ([null, []] as $alt) {
    $t = $alt === null ? 'ohne Feld' : 'Feld aus';
    $k = aufbau($alt);
    melder($k, true);
    gleich(an($k), [], $t . ', hell: nichts');
    Sym::setze($k['Lux'], 150.0);
    Sym::weiter(2);
    gleich(count(an($k)), 3, $t . ', wird dunkel: alle');
    melder($k, false);
    gleich(an($k), [], $t . ': aus');
    // brennt schon eine Lampe, schaltet Präsenz die übrigen nicht dazu
    Sym::telegramm($k['Decke'], true);
    Sym::weiter(2);
    melder($k, true);
    gleich(an($k), ['Decke'], $t . ': eine Lampe brennt schon');
    $k = aufbau($alt, 9999.0, false);
    melder($k, true);
    gleich(count(an($k)), 3, $t . ', ohne Helligkeitssensor: alle');
}

// Anstoß von außen nach dem Start: sofort prüfen, ohne selbst zu lesen, einmal je Start
$k = aufbau([], 50.0);
$m = Sym::$module[$k['M']];
$gelesen = 0;
foreach (['DeckeSt', 'SpiegelSt', 'RadioSt', 'Melder'] as $n) {
    Sym::$lesbar[$k[$n]] = function () use (&$gelesen): void { $gelesen++; };
}
$m->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
SetValue(Sym::wert($k['Melder']), true);
Sym::$post = [];
Sym::weiter(290);
gleich(an($k), [], 'nach dem Start fünf Minuten auf den Anstoß warten');
$m->RequestAction('Startzustand', 0);
Sym::weiter(2);
gleich([count(an($k)), $gelesen], [3, 0], 'Anstoß: Licht nach Präsenz, ohne zu lesen');
$ab = count(Sym::$telegramme);
$m->RequestAction('Startzustand', 0);
Sym::weiter(400);
gleich([Sym::gesendet($ab), $gelesen], [[], 0], 'der Anstoß wirkt nur einmal, der eigene Start entfällt');
$m->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
Sym::weiter(370);
gleich($gelesen, 4, 'ohne Anstoß liest das Modul nach 5 bis 6 Minuten selbst');

echo $anzahl . ' Prüfungen, ' . $fehler . " Fehler\n";
exit($fehler ? 1 : 0);
