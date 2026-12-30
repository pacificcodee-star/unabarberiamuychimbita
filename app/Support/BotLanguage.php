<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Interpretación tolerante de texto libre de WhatsApp: sin acentos, con abreviaturas,
 * letras repetidas, errores de escritura y nombres escritos a medias.
 */
final class BotLanguage
{
    private const SHORTHANDS = [
        'q' => 'que',
        'k' => 'que',
        'xq' => 'porque',
        'xk' => 'porque',
        'xfa' => 'por favor',
        'xfavor' => 'por favor',
        'porfa' => 'por favor',
        'porfis' => 'por favor',
        'plis' => 'por favor',
        'pls' => 'por favor',
        'kiero' => 'quiero',
        'quero' => 'quiero',
        'nesesito' => 'necesito',
        'nececito' => 'necesito',
        'ora' => 'hora',
        'orita' => 'horita',
        'tmb' => 'tambien',
        'dnd' => 'donde',
        'aki' => 'aqui',
        'ola' => 'hola',
        'pa' => 'para',
        'cn' => 'con',
        'kon' => 'con',
        'pq' => 'porque',
        'x' => 'por',
    ];

    private const CONNECTORS = [
        'de', 'del', 'la', 'el', 'los', 'las', 'un', 'una', 'unos', 'unas',
        'y', 'e', 'o', 'u', 'con', 'para', 'por', 'en', 'a', 'al', 'mi', 'mis',
        'su', 'sus', 'lo', 'le', 'se', 'me', 'te', 'que', 'favor',
    ];

    private const GENERIC = [
        'cita', 'citas', 'turno', 'turnos', 'hora', 'horas', 'horita', 'agendar',
        'agenda', 'agendame', 'reservar', 'reserva', 'reservame', 'sacar', 'pedir',
        'tomar', 'barbero', 'barberos', 'barberia', 'servicio', 'servicios', 'quiero',
        'queria', 'necesito', 'quisiera', 'puede', 'pueden', 'poder', 'hola',
        'buenas', 'buenos', 'dias', 'tardes', 'noches', 'disponible', 'disponibilidad',
        'rapido', 'rapida', 'pronto', 'antes', 'posible', 'hoy', 'manana', 'ya', 'ahora',
    ];

    private const NUMBER_WORDS = [
        'uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5,
        'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11,
        'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15, 'dieciseis' => 16,
        'diecisiete' => 17, 'dieciocho' => 18, 'diecinueve' => 19, 'veinte' => 20,
    ];

    /** Texto en minúsculas, sin acentos, sin signos, con abreviaturas y letras repetidas normalizadas. */
    public static function normalize(string $text): string
    {
        $text = preg_replace('/\b(a|p)\s*\.\s*m\s*\.?/u', '$1 m', Str::ascii(mb_strtolower($text, 'UTF-8'))) ?? '';
        // Los puntos de "a. m." se limpian antes de quitar todo lo que no sea letra o número.
        $text = preg_replace('/[^a-z0-9:]+/', ' ', $text) ?? '';
        $text = preg_replace('/\b(a|p) m\b/', '$1m', $text) ?? '';
        $text = str_replace(':', ' ', $text);

        $parts = preg_split('/\s+/', trim($text)) ?: [];
        $out = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $part = (string) preg_replace('/([a-z0-9])\1{2,}/', '$1', $part);
            $part = self::SHORTHANDS[$part] ?? $part;

            foreach (explode(' ', $part) as $piece) {
                if ($piece !== '') {
                    $out[] = $piece;
                }
            }
        }

        return implode(' ', $out);
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $normalized = self::normalize($text);

        return $normalized === '' ? [] : explode(' ', $normalized);
    }

    /**
     * ¿Alguna frase aparece en el texto? Además de la frase exacta, acepta plurales,
     * diminutivos, errores de una o dos letras y palabras escritas a medias.
     *
     * @param list<string> $phrases
     */
    public static function has(string $text, array $phrases): bool
    {
        $text = self::normalize($text);

        if ($text === '') {
            return false;
        }

        $tokens = explode(' ', $text);

        foreach ($phrases as $phrase) {
            $needle = self::normalize((string) $phrase);

            if ($needle === '') {
                continue;
            }

            if (self::containsPhrase($text, $needle)) {
                return true;
            }

            $needleTokens = explode(' ', $needle);

            if (count($needleTokens) > 4) {
                continue;
            }

            $all = true;

            foreach ($needleTokens as $token) {
                if (strlen($token) < 3) {
                    if (! in_array($token, $tokens, true)) {
                        $all = false;
                        break;
                    }
                    continue;
                }

                if (! self::anyTokenMatches($token, $tokens)) {
                    $all = false;
                    break;
                }
            }

            if ($all) {
                return true;
            }
        }

        return false;
    }

    /**
     * Como has(), pero las palabras de la frase deben aparecer seguidas y en el mismo orden.
     * Útil para fechas: "mañana en la tarde" no es "en la mañana".
     *
     * @param list<string> $phrases
     */
    public static function hasOrdered(string $text, array $phrases): bool
    {
        $textTokens = explode(' ', self::normalize($text));

        if ($textTokens === ['']) {
            return false;
        }

        foreach ($phrases as $phrase) {
            $normalized = self::normalize((string) $phrase);

            if ($normalized === '') {
                continue;
            }

            $needle = explode(' ', $normalized);
            $length = count($needle);

            for ($i = 0; $i <= count($textTokens) - $length; $i++) {
                $matches = true;

                for ($j = 0; $j < $length; $j++) {
                    if (! self::tokenMatches($needle[$j], $textTokens[$i + $j])) {
                        $matches = false;
                        break;
                    }
                }

                if ($matches) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function asksCancel(string $text): bool
    {
        return self::has($text, [
            'cancelar', 'cancela', 'cancelo', 'cancelen', 'cancelame', 'cancelalo', 'cancelala',
            'anular', 'anulo', 'anula', 'anule', 'no podre ir', 'no podre asistir', 'no puedo ir',
            'no puedo asistir', 'no voy a poder', 'no voy a ir', 'no asistire', 'no llegare',
            'no alcanzo', 'mejor no', 'quitar mi', 'eliminar mi', 'borrar mi', 'ya no voy', 'ya no puedo',
        ]);
    }

    public static function wantsCita(string $text): bool
    {
        return self::has($text, [
            'cita', 'agendar', 'agenda', 'reservar', 'reserva', 'separar', 'hora', 'horita',
            'cupo', 'disponibilidad', 'disponible', 'espacio', 'hueco', 'desocupado', 'libre',
        ]);
    }

    public static function wantsTurno(string $text): bool
    {
        return self::has($text, ['turno', 'turnito', 'fila', 'llegada', 'orden de llegada', 'walk in']);
    }

    public static function wantsSoonest(string $text): bool
    {
        return self::has($text, [
            'lo antes posible', 'cuanto antes', 'lo mas rapido', 'lo mas pronto', 'mas rapido',
            'mas pronto', 'reciente', 'mas reciente', 'mas cercano', 'mas proximo', 'lo antes',
            'antes posible', 'pronto', 'rapido', 'rapida', 'inmediato', 'inmediata',
            'menos espera', 'menor espera', 'mas desocupado', 'mas desocupada', 'mas libre',
            'mas disponible', 'el primero', 'la primera', 'primer cupo', 'primer turno',
            'primer espacio', 'el que sea', 'la que sea', 'cualquiera', 'me da igual', 'lo que sea',
            'disponible', 'disponibilidad', 'desocupado', 'desocupada', 'libre', 'cupo', 'hueco',
            'espacio', 'ya', 'ahora',
        ]);
    }

    /**
     * Elige un nombre de servicio o barbero mencionado en el texto, aunque esté incompleto
     * o con errores. Devuelve la llave original o null si no hay una coincidencia clara.
     *
     * @param array<int|string, string> $names
     */
    public static function bestMatch(string $text, array $names): int|string|null
    {
        $textNorm = self::normalize($text);

        if ($textNorm === '') {
            return null;
        }

        $textTokens = explode(' ', $textNorm);
        $bestKey = null;
        $bestScore = 0.0;
        $tie = false;

        foreach ($names as $key => $name) {
            $nameNorm = self::normalize((string) $name);

            if ($nameNorm === '') {
                continue;
            }

            $allTokens = explode(' ', $nameNorm);
            $words = array_values(array_filter($allTokens, fn (string $token) => ! in_array($token, self::CONNECTORS, true)));

            if ($words === []) {
                continue;
            }

            $distinctive = array_values(array_filter($words, fn (string $token) => ! in_array($token, self::GENERIC, true)));

            if ($distinctive === []) {
                $distinctive = $words;
            }

            $matched = 0;
            $matchedChars = 0;

            foreach ($distinctive as $token) {
                if (self::anyTokenMatches($token, $textTokens)) {
                    $matched++;
                    $matchedChars += strlen($token);
                }
            }

            if ($matched === 0) {
                continue;
            }

            $exact = 0;
            foreach ($words as $token) {
                if (in_array($token, $textTokens, true)) {
                    $exact++;
                }
            }

            // Cuenta más quien cubre más palabras propias ("Corte + Barba" gana a "Corte"
            // si el cliente escribió "corte y barba") y también quien cubre todo su nombre.
            $coverage = $matched / count($distinctive);
            $unmatched = count($distinctive) - $matched;
            $full = self::containsPhrase($textNorm, $nameNorm);
            $score = $matchedChars
                + ($coverage * 6.0)
                + ($exact * 0.5)
                + ($full ? 1.0 : 0.0)
                - ($unmatched * 2.0);

            if ($score > $bestScore + 0.01) {
                $bestKey = $key;
                $bestScore = $score;
                $tie = false;
            } elseif (abs($score - $bestScore) <= 0.01) {
                $tie = true;
            }
        }

        return $tie ? null : $bestKey;
    }

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    /** Identifica el día solicitado aunque no aparezca en la lista de días libres. */
    public static function calendarDay(string $text): ?string
    {
        $text = self::normalize($text);
        if (! preg_match('/\b(primero|\d{1,2}) (?:de )?('.implode('|', self::MONTHS).')(?: (?:de )?(\d{4}))?\b/', $text, $m)) {
            return null;
        }

        $month = array_search($m[2], self::MONTHS, true) + 1;
        $day = $m[1] === 'primero' ? 1 : (int) $m[1];
        $year = (int) ($m[3] ?? (today()->year + (int) ($month < today()->month)));

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : '';
    }

    /**
     * Preferencia de fecha escrita con palabras: "hoy", "mañana", "el lunes", "lo antes posible"…
     *
     * @param list<string> $dates fechas disponibles en formato Y-m-d, ordenadas
     * @return array{date: ?string, soonest: bool, any: bool}
     */
    public static function datePreference(string $text, array $dates): array
    {
        $text = self::normalize($text);
        $dates = array_values($dates);
        $available = array_fill_keys($dates, true);
        $calendarDay = self::calendarDay($text);
        if ($calendarDay !== null) {
            return ['date' => isset($available[$calendarDay]) ? $calendarDay : null, 'soonest' => false, 'any' => true];
        }

        $soonest = self::has($text, [
            'lo antes posible', 'cuanto antes', 'lo mas rapido', 'lo mas pronto', 'mas rapido',
            'mas pronto', 'reciente', 'pronto', 'rapido', 'rapida', 'el primero', 'la primera',
            'primero', 'primera', 'ya', 'ahora', 'inmediato', 'disponible', 'disponibilidad',
            'desocupado', 'desocupada', 'mas desocupado', 'mas libre', 'mas disponible', 'menos espera',
        ]);

        if (self::hasOrdered($text, ['cualquier dia', 'cualquier fecha', 'el que sea', 'la que sea', 'cualquiera', 'me da igual', 'lo que sea'])) {
            return ['date' => $dates[0] ?? null, 'soonest' => $soonest, 'any' => true];
        }

        $today = now()->startOfDay();
        $target = null;
        $tokens = explode(' ', $text);
        $tomorrowAt = null;

        foreach ($tokens as $index => $token) {
            if (self::tokenMatches('manana', $token)) {
                $previous = $tokens[$index - 1] ?? '';
                $beforePrevious = $tokens[$index - 2] ?? '';
                $isMorningWord = $previous === 'esta'
                    || ($previous === 'la' && in_array($beforePrevious, ['en', 'de', 'por'], true))
                    || ($previous === 'de' && $index === 1 && count($tokens) <= 2);

                if (! $isMorningWord) {
                    $tomorrowAt = $index;
                    break;
                }
            }
        }

        if (self::hasOrdered($text, ['pasado manana'])) {
            $target = $today->copy()->addDays(2);
        } elseif (self::hasOrdered($text, ['hoy'])) {
            $target = $today->copy();
        } elseif ($tomorrowAt !== null) {
            // "mañana en la tarde" o "mañana por la noche" son para el día siguiente.
            $target = $today->copy()->addDay();
        } elseif (self::hasOrdered($text, [
            'esta manana', 'en la manana', 'de la manana', 'por la manana', 'de manana',
            'esta tarde', 'esta noche',
            'en la tarde', 'de la tarde', 'por la tarde',
            'en la noche', 'de la noche', 'por la noche',
            'temprano',
        ])) {
            $target = $today->copy();
        } else {
            $days = ['domingo' => 0, 'lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6];

            foreach ($days as $name => $dayOfWeek) {
                if (self::hasOrdered($text, [$name])) {
                    $target = $today->copy()->addDays(($dayOfWeek - $today->dayOfWeek + 7) % 7);
                    break;
                }
            }
        }

        if ($target !== null) {
            $date = $target->toDateString();

            return ['date' => isset($available[$date]) ? $date : null, 'soonest' => $soonest, 'any' => true];
        }

        if ($soonest) {
            return ['date' => $dates[0] ?? null, 'soonest' => true, 'any' => true];
        }

        return ['date' => null, 'soonest' => false, 'any' => false];
    }

    /** Hora pedida con palabras o números ("a las 3", "3:30 p. m.", "en la tarde", "la primera"). */
    public static function requestedSlot(string $text, array $slots): ?string
    {
        $slots = array_values(array_map('strval', $slots));

        if ($slots === []) {
            return null;
        }

        $minutes = self::requestedMinutes($text);

        if ($minutes !== []) {
            // Una hora concreta nunca autoriza a escoger otra, aunque esté cerca.
            foreach ($minutes as $wanted) {
                $slot = sprintf('%02d:%02d', intdiv($wanted, 60), $wanted % 60);
                if (in_array($slot, $slots, true)) {
                    return $slot;
                }
            }

            return null;
        }

        $normalized = self::normalize($text);
        if (self::calendarDay($text) !== null) {
            return null;
        }

        if (self::hasOrdered($normalized, ['lo mas tarde', 'mas tarde', 'el ultimo', 'la ultima', 'ultimo', 'ultima', 'al final'])) {
            return $slots[count($slots) - 1];
        }

        $byHour = function (int $from, int $to) use ($slots): ?string {
            foreach ($slots as $slot) {
                if (preg_match('/\A(\d{2}):/', $slot, $match) === 1) {
                    $hour = (int) $match[1];

                    if ($hour >= $from && $hour < $to) {
                        return $slot;
                    }
                }
            }

            return null;
        };

        foreach ([
            ['en la manana', 'de la manana', 'por la manana', 'temprano'],
            ['en la tarde', 'de la tarde', 'por la tarde'],
            ['en la noche', 'de la noche', 'por la noche'],
        ] as $index => $period) {
            if (self::hasOrdered($normalized, $period)) {
                $slot = match ($index) {
                    0 => $byHour(0, 12),
                    1 => $byHour(12, 19) ?? $byHour(12, 24),
                    default => $byHour(18, 24) ?? $byHour(12, 24),
                };

                if ($slot !== null) {
                    return $slot;
                }
            }
        }

        if (self::has($normalized, [
            'lo antes posible', 'cuanto antes', 'lo mas rapido', 'lo mas pronto', 'mas rapido',
            'mas pronto', 'lo antes', 'pronto', 'rapido', 'rapida', 'el primero', 'la primera',
            'primero', 'primera', 'el que sea', 'la que sea', 'cualquiera', 'me da igual',
            'lo que sea', 'ya', 'ahora', 'inmediato', 'disponible', 'disponibilidad',
            'desocupado', 'desocupada', 'mas desocupado', 'mas libre', 'mas disponible', 'menos espera',
        ])) {
            return $slots[0];
        }

        return null;
    }

    public static function hasRequestedTime(string $text): bool
    {
        return self::requestedMinutes($text) !== [];
    }

    /** @return list<int> minutos desde medianoche que el cliente pidió en el texto */
    private static function requestedMinutes(string $text): array
    {
        $clean = Str::ascii(mb_strtolower($text, 'UTF-8'));
        $clean = str_replace(['a.m.', 'p.m.', 'a. m.', 'p. m.', 'a.m', 'p.m'], ['am', 'pm', 'am', 'pm', 'am', 'pm'], $clean);
        // El 1 de enero no significa la 1 p. m. También acepta «4pm» sin espacio.
        $clean = preg_replace('/\b(primero|\d{1,2}) (?:de )?('.implode('|', self::MONTHS).')\b/', ' ', $clean);
        $clean = preg_replace('/(\d)(am|pm)\b/', '$1 $2', $clean);
        $clean = preg_replace('/[^a-z0-9:]+/', ' ', $clean) ?? '';
        $tokens = preg_split('/\s+/', trim($clean)) ?: [];
        $minutes = [];

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $hour = null;
            $minute = 0;

            if (preg_match('/\A(\d{1,2}):(\d{2})\z/', $token, $match) === 1) {
                $hour = (int) $match[1];
                $minute = (int) $match[2];
            } elseif (preg_match('/\A(\d{1,2})\z/', $token, $match) === 1) {
                $hour = (int) $match[1];
            } elseif (isset(self::NUMBER_WORDS[$token])) {
                $hour = self::NUMBER_WORDS[$token];
            }

            if ($hour === null) {
                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            $next2 = $tokens[$i + 2] ?? null;

            if ($minute === 0) {
                if ($next === 'media') {
                    $minute = 30;
                } elseif ($next === 'cuarto') {
                    $minute = 15;
                } elseif ($next === 'y' && ($next2 === 'media' || $next2 === 'cuarto')) {
                    $minute = $next2 === 'media' ? 30 : 15;
                } elseif ($next !== null && preg_match('/\A(\d{2})\z/', $next, $m) === 1 && (int) $m[1] < 60 && ! str_contains($token, ':')) {
                    $minute = (int) $m[1];
                }
            }

            if ($hour > 23 || $minute > 59) {
                continue;
            }

            $suffix = $tokens[$i + 1] ?? '';
            $suffix2 = $tokens[$i + 2] ?? '';
            $suffix3 = $tokens[$i + 3] ?? '';
            $suffix4 = $tokens[$i + 4] ?? '';
            $suffixText = $suffix.' '.$suffix2.' '.$suffix3.' '.$suffix4;
            $pm = preg_match('/\b(pm|tarde|noche)\b/', $suffixText) === 1;
            $am = preg_match('/\b(am|manana)\b/', $suffixText) === 1;

            if ($pm && $hour < 12) {
                $hour += 12;
            } elseif ($am && $hour === 12) {
                $hour = 0;
            }

            $base = ($hour * 60) + $minute;
            $minutes[] = $base;

            if (! $pm && ! $am && $hour >= 1 && $hour <= 11) {
                $minutes[] = ((($hour + 12) % 24) * 60) + $minute;
            }
        }

        return array_values(array_unique($minutes));
    }

    /** @param list<string> $tokens */
    private static function anyTokenMatches(string $needle, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (self::tokenMatches($needle, $token)) {
                return true;
            }
        }

        return false;
    }

    private static function tokenMatches(string $needle, string $token): bool
    {
        if ($needle === $token) {
            return true;
        }

        $a = strlen($needle);
        $b = strlen($token);
        $min = min($a, $b);

        if ($min < 4) {
            return false;
        }

        $common = 0;
        $limit = min($a, $b);

        while ($common < $limit && $needle[$common] === $token[$common]) {
            $common++;
        }

        if ($common === $min) {
            if (abs($a - $b) <= 2) {
                return true;
            }

            if ($common >= 6 && $min >= 8) {
                return true;
            }
        }

        if ($common >= 4 && $min >= 5 && abs($a - $b) <= 1) {
            return true;
        }

        if ($common >= 5 && $min >= 6 && abs($a - $b) <= 2) {
            return true;
        }

        if ($common >= 6 && $min >= 8) {
            return true;
        }

        // Palabras de 4 letras solo aceptan plural o sufijo ("cita"→"citas"); un cambio de letra
        // como "hola"→"hora" sería un falso positivo.
        if ($min < 5) {
            return false;
        }

        return levenshtein($needle, $token) <= ($min >= 6 ? 2 : 1);
    }

    private static function containsPhrase(string $text, string $phrase): bool
    {
        return preg_match('/(?<![a-z0-9])'.preg_quote($phrase, '/').'(?![a-z0-9])/', $text) === 1;
    }
}
