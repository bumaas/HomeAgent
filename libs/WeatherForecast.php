<?php

declare(strict_types=1);

/**
 * Wettervorhersage aus einer Wetterinstanz (B21): macht aus deren Variablen (Ident => Wert) kommende Abschnitte, deren
 * Aufbau nicht vom Wettermodul abhängt. Ein weiteres Modul bekommt hier seinen eigenen Leser. Kommt ohne Symcon aus.
 */
final class WeatherForecast
{
    /** Module, deren Vorhersage gelesen wird: OpenWeatherData (OpenWeatherMap, 3-Stunden-Abschnitte) */
    public const MODULES = ['{8072158E-53BF-482A-B925-F4FBE522CEF2}'];

    /** OpenWeatherData kennt höchstens 40 Abschnitte (fünf Tage) */
    private const SLOTS_MAX = 40;

    /** Länge eines Abschnitts in Sekunden */
    private const SLOT_SECONDS = 10800;

    /**
     * Kommende Abschnitte, nach der Zeit geordnet; der laufende gehört dazu. null in einem Feld heißt „nicht bekannt“
     * (im Wettermodul abgeschaltet), nicht 0.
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
        return array_last(self::all($values))['end'] ?? null;
    }

    /**
     * Das Wettermodul nennt den Zeitpunkt „Beginn des Vorhersage-Zeitraumes“, er ist aber das Ende: OpenWeatherMap gibt den
     * Regen „for last 3 hours“ an, und die Liste enthält nur kommende Zeitpunkte (nuc 28.12.2026: um 19:13 stand 22:00 vorn).
     * Einen Abschnitt ohne Daten schreibt das Modul mit Zeitpunkt 0.
     *
     * @param array<string, mixed> $values
     * @return list<array{start: int, end: int, tempMin: ?float, tempMax: ?float, rain: ?float, snow: ?float, probability: ?float, wind: ?float, humidity: ?float, text: ?string}>
     */
    private static function all(array $values): array
    {
        $slots = [];
        for ($i = 0; $i < self::SLOTS_MAX; $i++) {
            $value = static fn (string $field): mixed => $values[sprintf('HourlyForecast%s_%02d', $field, $i)] ?? null;
            $number = static fn (string $field): ?float => is_int($value($field)) || is_float($value($field)) ? (float)$value($field) : null;
            $end = (int)$number('Begin');
            if ($end <= 0) {
                continue;
            }
            $text = $value('Conditions');
            $slots[] = [
                'start'       => $end - self::SLOT_SECONDS,
                'end'         => $end,
                'tempMin'     => $number('TemperatureMin'),
                'tempMax'     => $number('TemperatureMax'),
                'rain'        => $number('Rain_3h'),
                'snow'        => $number('Snow_3h'),
                'probability' => $number('RainProbability'),
                'wind'        => $number('WindSpeed'),
                'humidity'    => $number('Humidity'),
                'text'        => is_string($text) && trim($text) !== '' ? trim($text) : null,
            ];
        }
        usort($slots, static fn (array $a, array $b): int => $a['end'] <=> $b['end']);
        return $slots;
    }
}
