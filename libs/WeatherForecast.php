<?php

declare(strict_types=1);

/**
 * Wettervorhersage aus einer Wetterinstanz (B21): macht aus deren Variablen (Ident => Wert) kommende Abschnitte, deren
 * Aufbau nicht vom Wettermodul abhängt. Ein weiteres Modul bekommt hier seinen eigenen Leser. Kommt ohne Symcon aus.
 */
final class WeatherForecast
{
    /** Module, deren Vorhersage gelesen wird: OpenWeatherData (3-Stunden-Abschnitte) und OpenWeatherOneCall (Tage und Stunden), beide OpenWeatherMap */
    public const MODULES = ['{8072158E-53BF-482A-B925-F4FBE522CEF2}', '{99C682F3-C735-9EBD-5F74-B1F19518228B}'];

    /** OpenWeatherData kennt höchstens 40 Abschnitte (fünf Tage) */
    private const SLOTS_MAX = 40;

    /** OpenWeatherOneCall kennt höchstens sieben Tage */
    private const DAYS_MAX = 7;

    /** OpenWeatherOneCall kennt höchstens 48 Stunden */
    private const HOURS_MAX = 48;

    /** Länge eines Abschnitts von OpenWeatherData in Sekunden; was länger ist, ist ein ganzer Tag */
    private const SLOT_SECONDS = 10800;

    /** So viele Stunden ab jetzt nennt die Antwort auch die einzelnen Abschnitte, danach nur eine Zeile je Tag */
    private const STEP_HOURS = 48;

    /**
     * Kommende Abschnitte, nach der Zeit geordnet; der laufende gehört dazu. OpenWeatherOneCall liefert erst ganze Tage, dann
     * Stunden, beides für dieselbe Zeit. null in einem Feld heißt „nicht bekannt“ (im Wettermodul abgeschaltet), nicht 0.
     *
     * @param array<string, mixed> $values Ident => Wert
     * @return list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>
     */
    public static function slots(array $values, int $now): array
    {
        return array_values(array_filter(self::all($values), static fn (array $slot): bool => $slot['end'] > $now));
    }

    /**
     * Was an der Vorhersage fehlt: null = nichts, „empty“ = die Instanz enthält keine, „stale“ = alle Abschnitte sind vorbei.
     *
     * @param array<string, mixed> $values
     */
    public static function problem(array $values, int $now): ?string
    {
        $end = self::end($values);
        return $end === null ? 'empty' : ($end <= $now ? 'stale' : null);
    }

    /**
     * Ende des letzten Abschnitts; null = keine Vorhersage.
     *
     * @param array<string, mixed> $values
     */
    public static function end(array $values): ?int
    {
        $ends = array_column(self::all($values), 'end');
        return $ends === [] ? null : max($ends);
    }

    /**
     * Seit wann spätestens die Instanz keine neuen Daten hat; null = die Vorhersage ist aktuell. Ein Abruf liefert nur kommende
     * Abschnitte. Ist der erste gespeicherte länger als einen Abschnitt vorbei, kam seitdem keiner mehr (scheitert der Abruf,
     * lässt das Wettermodul die alten Werte stehen). Bei Tagen ist der erste nach jedem Abruf der heutige; die drei Stunden nach
     * Mitternacht lassen dem Wettermodul Zeit für den nächsten.
     *
     * OpenWeatherOneCall holt Tage und Stunden getrennt, eines kann allein ausfallen: „part“ nennt, was alt ist (days, steps,
     * all). Eine Vorhersage nur aus Tagen oder nur aus Abschnitten ist als Ganzes alt.
     *
     * @param array<string, mixed> $values
     * @return ?array{since: int, part: string}
     */
    public static function outdated(array $values, int $now): ?array
    {
        $old = $current = [];
        foreach (self::split(self::all($values)) as $part => $slots) {
            if ($slots === []) {
                continue;
            }
            if ($now - $slots[0]['end'] > self::SLOT_SECONDS) {
                $old[$part] = $slots[0]['end'];
            } else {
                $current[] = $part;
            }
        }
        return $old === [] ? null : ['since' => max($old), 'part' => $current === [] ? 'all' : (string)array_key_first($old)];
    }

    /**
     * Die Vorhersage als Text: Kopfzeile, bei alten Daten ein Hinweis darauf, je Tag eine Zeile (Temperatur, Regen und Schnee mit
     * ihren Zeiten, Wind, Wetterlage) und für die ersten 48 Stunden die Abschnitte. Was das Wettermodul nicht kennt, fehlt.
     * Kennt es den ganzen Tag, gilt dessen Zeile; Stunden stehen darunter, zu Abschnitten von drei Stunden zusammengefasst.
     *
     * @param non-empty-list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}> $slots aus slots()
     * @param callable(string): string $t Übersetzung
     * @param ?array{since: int, part: string} $outdated aus outdated()
     */
    public static function text(array $slots, int $now, callable $t, ?array $outdated = null): string
    {
        ['days' => $wholeDays, 'steps' => $steps] = self::split($slots);
        $first = $steps[0] ?? null;
        $last = $steps[count($steps) - 1] ?? null;
        $hourly = $first !== null && $first['end'] - $first['start'] < self::SLOT_SECONDS;
        $whole = array_combine(array_map(self::dayOf(...), $wholeDays), $wholeDays);
        $days = array_fill_keys(array_keys($whole), []);
        foreach ($steps as $slot) {
            $days[self::dayOf($slot)][] = $slot;
        }
        ksort($days);
        $lines = [match (true) {
            // Ganze Tage kennen keine Uhrzeiten; Mengen und Temperaturen gelten auch für die schon vergangenen Stunden von heute
            $steps === []     => sprintf($t('Weather forecast from %s to %s, only per day (the whole day, hours already past included), without times of day.'), array_key_first($days), array_key_last($days)),
            $wholeDays === [] => sprintf($t('Weather forecast from %s to %s, per day and in 3-hour steps for the next %d hours.'), date('Y-m-d H:i', $first['start']), date('Y-m-d H:i', $last['end']), self::STEP_HOURS),
            default           => sprintf($t('Weather forecast from %s to %s, per day (the whole day, hours already past included) and in 3-hour steps until %s.'), array_key_first($days), array_key_last($days), date('Y-m-d H:i', $last['end'])),
        }];
        // Ohne gespeicherten kommenden Tag stammen die Tageszeilen aus den aktuellen Stunden; den Ausfall der Tage nennt der Selbsttest
        if ($outdated !== null && !($outdated['part'] === 'days' && $wholeDays === [])) {
            $lines[] = sprintf(match ($outdated['part']) {
                'days'  => $t('The lines per day are outdated: the weather instance has received no new daily forecast since %s at the latest.'),
                'steps' => $t('The steps are outdated: the weather instance has received no new hourly forecast since %s at the latest.'),
                default => $t('This forecast is outdated: the weather instance has received no new data since %s at the latest.'),
            }, date('Y-m-d H:i', $outdated['since']));
        }
        $today = date('Y-m-d', $now);
        $tomorrow = date('Y-m-d', (int)mktime(12, 0, 0, (int)date('n', $now), (int)date('j', $now) + 1, (int)date('Y', $now)));
        foreach ($days as $day => $daySlots) {
            $label = $t(match ($day) {
                $today    => 'Today',
                $tomorrow => 'Tomorrow',
                default   => date('l', (int)strtotime($day . ' 12:00')),
            }) . ' (' . $day . ')';
            if (isset($whole[$day])) {
                $lines[] = $label . ': ' . implode(', ', self::dayParts([$whole[$day]], $t, true, false)) . '.';
            } else {
                // Gehörte ein Abschnitt davor oder danach noch zu diesem Tag, ist er nicht vollständig bekannt
                $length = $first['end'] - $first['start'];
                if ($daySlots[0] === $first && self::dayOf(['start' => $first['start'] - $length, 'end' => $first['start']]) === $day) {
                    $label = sprintf($t('%s from %s'), $label, date('H:i', $first['start']));
                }
                if ($daySlots[count($daySlots) - 1] === $last && self::dayOf(['start' => $last['end'], 'end' => $last['end'] + $length]) === $day) {
                    $label = sprintf($t('%s until %s'), $label, date('H:i', $last['end']));
                }
                // Kurz nach Mitternacht läuft noch ein Abschnitt des Vortags; dessen Wochentag klänge wie ein kommender
                if ($day < $today) {
                    $label = sprintf($t('Now until %s'), date('H:i', $daySlots[count($daySlots) - 1]['end']));
                }
                $lines[] = $label . ': ' . implode(', ', self::dayParts($daySlots, $t, $hourly)) . '.';
            }
            $coming = array_values(array_filter($daySlots, static fn (array $slot): bool => $slot['start'] < $now + self::STEP_HOURS * 3600));
            $texts = $hourly
                ? array_map(static fn (array $block): string => self::blockText($block, $t), self::blocks($coming))
                : array_map(static fn (array $slot): string => self::span($slot) . ' ' . implode(', ', self::stepParts($slot, $t)), $coming);
            if ($texts !== []) {
                $lines[] = sprintf($t('Steps: %s.'), implode('; ', $texts));
            }
        }
        return implode("\n", $lines);
    }

    /**
     * Ganze Tage und kürzere Abschnitte getrennt.
     *
     * @param list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}> $slots
     * @return array{days: list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>, steps: list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>}
     */
    private static function split(array $slots): array
    {
        $isDay = static fn (array $slot): bool => $slot['end'] - $slot['start'] > self::SLOT_SECONDS;
        return [
            'days'  => array_values(array_filter($slots, $isDay)),
            'steps' => array_values(array_filter($slots, static fn (array $slot): bool => !$isDay($slot))),
        ];
    }

    /**
     * Stunden eines Tages zu Abschnitten von drei Stunden der Uhr zusammengefasst, der erste beginnt mit der ersten Stunde.
     *
     * @param list<array<string, mixed>> $hours
     * @return list<non-empty-list<array<string, mixed>>>
     */
    private static function blocks(array $hours): array
    {
        $blocks = [];
        foreach ($hours as $hour) {
            $blocks[intdiv((int)date('G', $hour['start']), 3)][] = $hour;
        }
        return array_values($blocks);
    }

    /**
     * @param non-empty-list<array<string, mixed>> $block
     * @param callable(string): string $t
     */
    private static function blockText(array $block, callable $t): string
    {
        $span = self::span(['start' => $block[0]['start'], 'end' => $block[count($block) - 1]['end']]);
        // „0 %“ in jedem Abschnitt sagte nichts, was nicht schon „kein Regen“ sagt
        if (max(array_column($block, 'probability')) <= 0) {
            $block = array_map(static fn (array $hour): array => ['probability' => null] + $hour, $block);
        }
        // Regnet es den ganzen Abschnitt, stehen die Zeiten schon davor
        return $span . ' ' . str_replace(' (' . $span . ')', '', implode(', ', self::dayParts($block, $t, true)));
    }

    /**
     * Tag eines Abschnitts nach seiner Mitte: 22:00 bis 01:00 gehört zum Abend, 23:00 bis 02:00 zum neuen Tag.
     *
     * @param array{start: int, end: int, ...} $slot
     */
    private static function dayOf(array $slot): string
    {
        return date('Y-m-d', intdiv($slot['start'] + $slot['end'], 2));
    }

    /** @param array{start: int, end: int, ...} $slot */
    private static function span(array $slot): string
    {
        return date('H:i', $slot['start']) . '-' . date('H:i', $slot['end']);
    }

    /**
     * @param list<array<string, mixed>> $slots
     * @param callable(string): string $t
     * @param bool $precipitation OpenWeatherOneCall: Die Wahrscheinlichkeit heißt nach Niederschlag, sonst stünde an einem
     *                            Schneetag „kein Regen“ neben „Regenwahrscheinlichkeit 100 %“
     * @param bool $times Regen und Schnee mit ihren Zeiten; ein ganzer Tag kennt keine
     * @return list<string>
     */
    private static function dayParts(array $slots, callable $t, bool $precipitation = false, bool $times = true): array
    {
        $known = static fn (string $field): array => array_values(array_filter(array_column($slots, $field), static fn (mixed $v): bool => $v !== null));
        $parts = [self::temperature($known('tempMin'), $known('tempMax'), $t)];
        if ($known('rain') !== []) {
            $rain = array_sum($known('rain'));
            $parts[] = match (true) {
                $rain <= 0 => $t('no rain'),
                !$times    => sprintf($t('rain %s mm'), self::amount($rain)),
                default    => sprintf($t('rain %s mm (%s)'), self::amount($rain), self::times($slots, 'rain', $t)),
            };
        }
        $snow = array_sum($known('snow'));
        if ($snow > 0) {
            $parts[] = $times ? sprintf($t('snow %s mm (%s)'), self::amount($snow), self::times($slots, 'snow', $t)) : sprintf($t('snow %s mm'), self::amount($snow));
        }
        if ($known('probability') !== []) {
            $parts[] = sprintf($precipitation ? $t('precipitation probability %s %%') : $t('rain probability up to %s %%'), (string)round(max($known('probability'))));
        }
        if ($known('wind') !== []) {
            $parts[] = sprintf($t('wind up to %s km/h'), (string)round(max($known('wind'))));
        }
        $texts = array_count_values($known('text'));
        if ($texts !== []) {
            arsort($texts);
            $parts[] = count($texts) === 1 ? (string)array_key_first($texts) : sprintf($t('mostly %s'), (string)array_key_first($texts));
        }
        return array_values(array_filter($parts, static fn (?string $part): bool => $part !== null));
    }

    /**
     * @param array<string, mixed> $slot
     * @param callable(string): string $t
     * @return list<string>
     */
    private static function stepParts(array $slot, callable $t): array
    {
        return array_values(array_filter([
            self::temperature(array_filter([$slot['tempMin']], 'is_float'), array_filter([$slot['tempMax']], 'is_float'), $t),
            $slot['rain'] === null ? null : ($slot['rain'] > 0 ? sprintf($t('rain %s mm'), self::amount($slot['rain'])) : $t('no rain')),
            $slot['snow'] > 0 ? sprintf($t('snow %s mm'), self::amount($slot['snow'])) : null,
            $slot['wind'] === null ? null : sprintf($t('wind %s km/h'), (string)round($slot['wind'])),
            $slot['text'],
        ], static fn (?string $part): bool => $part !== null));
    }

    /**
     * @param array<int, float> $lowest
     * @param array<int, float> $highest
     * @param callable(string): string $t
     */
    private static function temperature(array $lowest, array $highest, callable $t): ?string
    {
        $all = array_merge($lowest, $highest);
        if ($all === []) {
            return null;
        }
        $from = self::number(min($all));
        $to = self::number(max($all));
        return $from === $to ? $from . ' °C' : sprintf($t('%s to %s °C'), $from, $to);
    }

    /**
     * Zeiten mit Regen oder Schnee, aufeinanderfolgende Abschnitte zusammengefasst. Ab 24 Stunden „ganztägig“, als Uhrzeiten
     * stünde da „01:00-01:00“.
     *
     * @param list<array<string, mixed>> $slots
     * @param callable(string): string $t
     */
    private static function times(array $slots, string $field, callable $t): string
    {
        $spans = [];
        foreach ($slots as $slot) {
            if ($slot[$field] === null || $slot[$field] <= 0) {
                continue;
            }
            $open = array_key_last($spans);
            if ($open !== null && $spans[$open]['end'] === $slot['start']) {
                $spans[$open]['end'] = $slot['end'];
            } else {
                $spans[] = ['start' => $slot['start'], 'end' => $slot['end']];
            }
        }
        return implode(', ', array_map(static fn (array $span): string => $span['end'] - $span['start'] >= 86400 ? $t('all day') : self::span($span), $spans));
    }

    /** Menge in mm mit einer Stelle; was fällt, steht nie als 0 da. */
    private static function amount(float $millimetres): string
    {
        return self::number(max(0.1, $millimetres));
    }

    private static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /**
     * Alle gespeicherten Abschnitte, auch vergangene. Welches Wettermodul es ist, zeigen die Idents: Tage und Stundenwerte
     * (`Rain_1h`) schreibt nur OpenWeatherOneCall; dessen Stunden dürfen nicht als 3-Stunden-Abschnitte gelten.
     *
     * @param array<string, mixed> $values
     * @return list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>
     */
    private static function all(array $values): array
    {
        $oneCall = isset($values['DailyForecastBegin_00']) || isset($values['HourlyForecastRain_1h_00']);
        return $oneCall ? array_merge(self::days($values), self::hours($values)) : self::steps($values);
    }

    /**
     * Stunden aus OpenWeatherOneCall. Der Zeitpunkt ist der Beginn: Um 18:54 stand 18:00 vorn (t/144611 #120), bei
     * OpenWeatherData ist es das Ende. Die Temperatur ist ein einzelner Wert. Reihenfolge und alte Einträge wie bei days().
     *
     * @param array<string, mixed> $values
     * @return list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>
     */
    private static function hours(array $values): array
    {
        $hours = [];
        for ($i = 0; $i < self::HOURS_MAX; $i++) {
            $start = (int)self::numberOf($values, 'HourlyForecast', 'Begin', $i);
            if ($start <= 0 || ($hours !== [] && $start <= $hours[count($hours) - 1]['start'])) {
                continue;
            }
            $temperature = self::numberOf($values, 'HourlyForecast', 'Temperature', $i);
            $hours[] = ['tempMin' => $temperature, 'tempMax' => $temperature] + self::slot($values, 'HourlyForecast', $i, $start, $start + 3600, 'Rain_1h', 'Snow_1h');
        }
        return $hours;
    }

    /**
     * Tage aus OpenWeatherOneCall, von Mitternacht bis Mitternacht; der Zeitpunkt des Wettermoduls ist 12:00 Ortszeit. Es schreibt
     * der Reihe nach und lässt Tage stehen, die ein Abruf nicht mehr liefert: Ein Tag, der nicht nach dem vorigen liegt, ist alt.
     *
     * @param array<string, mixed> $values
     * @return list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>
     */
    private static function days(array $values): array
    {
        $days = [];
        for ($i = 0; $i < self::DAYS_MAX; $i++) {
            $noon = (int)self::numberOf($values, 'DailyForecast', 'Begin', $i);
            if ($noon <= 0) {
                continue;
            }
            [$year, $month, $day] = array_map('intval', explode('-', date('Y-n-j', $noon)));
            $start = (int)mktime(0, 0, 0, $month, $day, $year);
            if ($days !== [] && $start <= $days[count($days) - 1]['start']) {
                continue;
            }
            $days[] = self::slot($values, 'DailyForecast', $i, $start, (int)mktime(0, 0, 0, $month, $day + 1, $year), 'Rain', 'Snow');
        }
        return $days;
    }

    /**
     * 3-Stunden-Abschnitte aus OpenWeatherData.
     * Das Wettermodul nennt den Zeitpunkt „Beginn des Vorhersage-Zeitraumes“, er ist aber das Ende: OpenWeatherMap gibt den
     * Regen „for last 3 hours“ an, und die Liste enthält nur kommende Zeitpunkte (nuc 28.12.2026: um 19:13 stand 22:00 vorn).
     * Einen Abschnitt ohne Daten schreibt das Modul mit Zeitpunkt 0. Es schreibt der Reihe nach; steht ein Zeitpunkt deshalb kurz
     * zweimal da, gilt der vordere, neue.
     *
     * @param array<string, mixed> $values
     * @return list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>
     */
    private static function steps(array $values): array
    {
        $slots = [];
        for ($i = 0; $i < self::SLOTS_MAX; $i++) {
            $end = (int)self::numberOf($values, 'HourlyForecast', 'Begin', $i);
            if ($end <= 0 || isset($slots[$end])) {
                continue;
            }
            $slots[$end] = self::slot($values, 'HourlyForecast', $i, $end - self::SLOT_SECONDS, $end, 'Rain_3h', 'Snow_3h');
        }
        ksort($slots);
        return array_values($slots);
    }

    /**
     * @param array<string, mixed> $values
     * @return array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}
     */
    private static function slot(array $values, string $prefix, int $index, int $start, int $end, string $rain, string $snow): array
    {
        $number = static fn (string $field): ?float => self::numberOf($values, $prefix, $field, $index);
        $text = $values[sprintf('%sConditions_%02d', $prefix, $index)] ?? null;
        return [
            'start'       => $start,
            'end'         => $end,
            'tempMin'     => $number('TemperatureMin'),
            'tempMax'     => $number('TemperatureMax'),
            'rain'        => $number($rain),
            'snow'        => $number($snow),
            'probability' => $number('RainProbability'),
            'wind'        => $number('WindSpeed'),
            'humidity'    => $number('Humidity'),
            'text'        => is_string($text) && trim($text) !== '' ? trim($text) : null,
        ];
    }

    /** @param array<string, mixed> $values */
    private static function numberOf(array $values, string $prefix, string $field, int $index): ?float
    {
        $value = $values[sprintf('%s%s_%02d', $prefix, $field, $index)] ?? null;
        return is_int($value) || is_float($value) ? (float)$value : null;
    }
}
