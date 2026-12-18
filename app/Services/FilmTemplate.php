<?php

namespace App\Services;

/**
 * Texts of the graduation film (intro, year header, outro), modelled on the "Ақөзен мектебі 20 жылдық" CapCut template.
 * A blank field is filled from the project name, e.g. "21 орта мектеп · 20 жылдық".
 */
class FilmTemplate
{
    /**
     * @return array{title: string, years: string, number: string, outro: string}
     */
    public static function defaults(): array
    {
        return ['title' => '', 'years' => '', 'number' => '', 'outro' => ''];
    }

    /**
     * @param  array<string, mixed>  $film
     * @return array{title: string, years: string, number: string, outro: string}
     */
    public static function resolve(string $projectName, array $film, ?int $year = null): array
    {
        $year ??= (int) date('Y');
        preg_match('/(\d+)\s*жыл/u', $projectName, $match);
        $anniversary = isset($match[1]) ? (int) $match[1] : null;
        $school = trim((string) preg_replace('/[·\-–—,]?\s*\d+\s*жылдық.*$/u', '', $projectName), " \t·-–—,");
        $start = $anniversary ? $year - $anniversary : null;

        $title = $school === '' ? 'Түлектер' : self::genitive($school);
        $title .= $start ? "\n$start жылы бітірген\nтүлектері" : "\nтүлектері";

        return [
            'title' => self::filled($film['title'] ?? null) ?? $title,
            'years' => self::filled($film['years'] ?? null) ?? ($start ? "$start - $year" : ''),
            'number' => self::filled($film['number'] ?? null) ?? ($anniversary ? (string) $anniversary : ''),
            'outro' => self::filled($film['outro'] ?? null) ?? "Назарларыңызға\nрахмет!",
        ];
    }

    /**
     * "Тегі Аты" is shown on two lines, as in the template.
     *
     * @return list<string>
     */
    public static function nameLines(string $name): array
    {
        $words = preg_split('/\s+/u', trim($name), 2) ?: [];

        return array_values(array_filter($words, fn (string $word) => $word !== ''));
    }

    /**
     * Kazakh genitive ending (ілік септік) for the last word: мектебі → мектебінің, мектеп → мектептің.
     */
    public static function genitive(string $phrase): string
    {
        $lower = mb_strtolower($phrase);
        $last = mb_substr($lower, -1);
        preg_match_all('/[аәеиоөұүыіэюяуё]/u', $lower, $vowels);
        $front = str_contains('әеіөүэи', (string) (end($vowels[0]) ?: 'а'));
        $ending = match (true) {
            str_contains('аәеиоөұүыіэюяуё', $last) => 'н',
            str_contains('мнңлрйзж', $last) => 'д',
            default => 'т',
        };

        return $phrase.$ending.($front ? 'ің' : 'ың');
    }

    private static function filled(mixed $value): ?string
    {
        $value = trim(str_replace("\r", '', (string) $value));

        return $value === '' ? null : $value;
    }
}
