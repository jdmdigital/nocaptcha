<?php
declare(strict_types=1);

namespace NoCaptcha;

/**
 * How likely is it that this message is spam, from 0 to 100?
 *
 * Picture a bell curve. A stranger stands in the middle, with half of it on either side: 50, a coin toss. Every clue then moves
 * them along the curve, good signs to the left and bad signs to the right, and the score is how much of the curve is behind
 * them. So the same clue moves an undecided score a lot and a lopsided one very little, and nobody quite reaches 0 or 100.
 *
 * Each clue is written as the percentage it would give a stranger if it were the only thing we knew. 50 changes nothing, 83 is
 * suspicious, 25 is reassuring.
 */
final class Score
{
    /**
     * The rules: config/score.php, then config/score.local.php if there is one, then whatever you pass in.
     *
     * @param array<string, mixed> $overrides Any part of the config. Clues merge one by one; lists replace the whole list.
     * @return array{tolerance: float, ham_width: float, clues: array<string, int>, phrases: array<string, int>, addresses: array<string, int>}
     */
    public static function config(array $overrides = []): array
    {
        static $files = null;
        if ($files === null) {
            $files = require dirname(__DIR__) . '/config/score.php';
            $local = dirname(__DIR__) . '/config/score.local.php';
            $files = is_file($local) ? self::merge($files, (array) require $local) : $files;
        }
        return self::merge($files, $overrides);
    }

    /**
     * The whole thing in one call. For more control, use clues(), phrases(), address(), combine() and decide() yourself.
     *
     * @param array{reasons?: list<string>} $verdict From Guard::verify().
     * @param array<string, mixed> $post The raw submission, for the noCAPTCHA fields.
     * @param array<string, mixed> $overrides Your settings, from a database or anywhere else. See config().
     * @return array{decision: 'allow'|'ham'|'spam', score: int, steps: list<array{clue: string, score: int}>, clues: list<string>}
     */
    public static function judge(array $verdict, array $post, string $name, string $message, string $email = '', array $overrides = []): array
    {
        $config = self::config($overrides);
        $clues = self::clues($verdict, $post, $name, $message, $email);
        $weights = array_intersect_key($config['clues'], array_flip($clues));
        foreach (self::phrases("$name $message", $config['phrases']) as $phrase => $percent) {
            $weights["“{$phrase}”"] = $percent;
        }
        $result = self::combine($weights + self::address($email, $config['addresses']));
        return ['decision' => self::decide($result['score'], ...self::lines((float) $config['tolerance'], (float) $config['ham_width']))] + $result + ['clues' => $clues];
    }

    /**
     * Read a submission that Guard::verify() did not reject.
     *
     * @param array{reasons?: list<string>} $verdict From Guard::verify().
     * @param array<string, mixed> $post The raw submission, for the noCAPTCHA fields.
     * @return list<string> Clue names, each a key of 'clues' in the config.
     */
    public static function clues(array $verdict, array $post, string $name, string $message, string $email = '', ?int $now = null): array
    {
        $clues = [];
        $reasons = $verdict['reasons'] ?? [];
        $typed = is_string($post['nc_edit_ms'] ?? null) && ctype_digit($post['nc_edit_ms']);
        $token = is_string($post['nc_token'] ?? null) ? $post['nc_token'] : '';
        $elapsed = ($now ?? time()) - (int) strstr($token, '.', true); // Not (int) $token: "1000.10e5…" would be read as scientific notation.

        if (in_array('checked_trap', $reasons, true) || in_array('filled_honeypot', $reasons, true)) {
            $clues[] = 'trap';
        }
        if (in_array('webdriver_reported', $reasons, true)) {
            $clues[] = 'webdriver';
        }
        if (in_array('repeated_message', $reasons, true)) {
            $clues[] = 'repeated_message';
        }
        if (!$typed) {
            $clues[] = 'untyped';
        } elseif (in_array('late_message_edit', $reasons, true)) {
            $clues[] = 'late_message_edit';
        }
        if (in_array('fast_submit', $reasons, true)) {
            $clues[] = $token !== '' && $elapsed <= 1 ? 'instant' : 'too_fast';
        } elseif ($typed && $token !== '' && $elapsed >= 0 && !in_array('late_message_edit', $reasons, true)) {
            $clues[] = 'human_pace';
        }
        return array_merge($clues, self::textClues($name, $message, $email));
    }

    /** The clues that only need the words. @return list<string> */
    public static function textClues(string $name, string $message, string $email = ''): array
    {
        $clues = [];
        $oddName = self::isRandom($name);
        $oddMessage = self::isRandom($message);
        if ($oddMessage && ($oddName || trim($name) === '')) {
            $clues[] = 'gibberish';
        } elseif ($oddMessage || $oddName) {
            $clues[] = 'odd_word';
        }
        if (preg_match('/\b(?:asdf|qwer|zxcv|hjkl)\w*/i', "$name $message")) {
            $clues[] = 'keyboard_mash';
        }
        $links = preg_match_all('~(?:https?://|\bwww\.)\S+~i', $message);
        if ($links > 0) {
            $clues[] = $links > 2 ? 'many_links' : 'link';
        }
        if (preg_match('/^([^@]+)@(?:gmail|googlemail)\.com$/i', trim($email), $m) && substr_count($m[1], '.') >= 4) {
            $clues[] = 'scattered_dots';
        }
        if (!$oddMessage && self::readsLikeSentences($message)) {
            $clues[] = 'real_sentences';
        }
        return $clues;
    }

    /** The listed phrases that appear in the text, as whole words. @param array<string, int> $phrases @return array<string, int> */
    public static function phrases(string $text, array $phrases): array
    {
        return array_filter($phrases, static function ($phrase) use ($text): bool {
            $words = preg_split('/[^\p{L}\p{N}]+/u', (string) $phrase, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            return $words !== [] && preg_match('/(?<![\p{L}\p{N}])' . implode('[^\p{L}\p{N}]+', $words) . '(?![\p{L}\p{N}])/iu', $text) === 1;
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The most specific rule for an address, or an empty array. "gmail.com" is a provider, ".ru" and ".co.uk" are endings, and
     * ".??" is any two-letter ending, meaning any country, that has no rule of its own.
     *
     * @param array<string, int> $rules
     * @return array<string, int> One rule at most.
     */
    public static function address(string $email, array $rules): array
    {
        $host = strtolower(substr((string) strrchr(trim($email), '@'), 1));
        $best = '';
        foreach (array_keys($rules) as $key) {
            $rule = strtolower((string) $key);
            if ($host === '' || $rule === '') {
                continue;
            }
            if ($rule === '.??') {
                $best = $best === '' && preg_match('/\.[a-z]{2}$/', $host) ? $rule : $best;
            } elseif (str_ends_with($rule[0] === '.' ? $host : ".$host", $rule[0] === '.' ? $rule : ".$rule")) {
                $best = $best === '.??' || strlen($rule) > strlen($best) ? $rule : $best;
            }
        }
        return $best === '' ? [] : [$best => $rules[$best] ?? 50];
    }

    /** Read rules people typed, one per line: "pre approved = 83". No number means 83. @return array<string, int> */
    public static function parseRules(string $text): array
    {
        $rules = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*(.+?)\s*(?:=\s*(\d{1,3})\s*%?)?\s*$/u', $line, $m)) {
                $rules[strtolower($m[1])] = max(1, min(99, (int) ($m[2] ?? 83)));
            }
        }
        return $rules;
    }

    /** The other way around, for a settings screen. @param array<string, int> $rules */
    public static function formatRules(array $rules): string
    {
        return implode("\n", array_map(static fn ($rule, $percent): string => "$rule = $percent", array_keys($rules), $rules));
    }

    /**
     * Combine clues into one probability, and show the work.
     *
     * @param array<string, int|float> $weights Clue => what it would say by itself, 1 to 99.
     * @return array{score: int, steps: list<array{clue: string, score: int}>}
     */
    public static function combine(array $weights): array
    {
        $place = 0.0; // Standard deviations from the middle.
        $steps = [];
        foreach ($weights as $clue => $percent) {
            $place += self::place((float) $percent);
            $steps[] = ['clue' => (string) $clue, 'score' => self::percent($place)];
        }
        return ['score' => self::percent($place), 'steps' => $steps];
    }

    /** Where ham and spam start, as scores. @return array{int, int} */
    public static function lines(float $tolerance, float $hamWidth): array
    {
        $ham = max(1, min(98, self::percent($tolerance - abs($hamWidth) / 2)));
        return [$ham, max($ham + 1, self::percent($tolerance + abs($hamWidth) / 2))];
    }

    /** @return 'allow'|'ham'|'spam' */
    public static function decide(int $score, int $hamFrom, int $spamFrom): string
    {
        return $score < $hamFrom ? 'allow' : ($score < $spamFrom ? 'ham' : 'spam');
    }

    /** True when the text is nothing but random letters. One real word clears it. */
    public static function isRandom(string $text): bool
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 4) {
            return false;
        }
        foreach ($words as $word) {
            if (!preg_match('/^[A-Za-z0-9]{8,}$/', $word) || !preg_match('/[A-Za-z]{6}/', $word)) {
                return false;
            }
            // Capitals in the middle of a word: McDonald has one, ZEzcSWASwSbcYvodIQw has four.
            if (preg_match_all('/[a-z](?=[A-Z])/', $word) < 3 && !preg_match('/[bcdfghjklmnpqrstvwxz]{7}/i', $word)) {
                return false;
            }
        }
        return true;
    }

    /** Five or more words, mostly of ordinary length. Works in any language that puts spaces between words. */
    private static function readsLikeSentences(string $text): bool
    {
        $text = preg_replace('~(?:https?://|www\.)\S+~i', ' ', $text) ?? '';
        $count = preg_match_all('/[\p{L}\p{M}’\'-]+/u', $text, $m);
        if (!$count || $count < 5) {
            return false;
        }
        $ordinary = array_filter($m[0], static fn (string $word): bool => preg_match('/^.{1,14}$/u', $word) === 1 && !self::isRandom($word));
        return count($ordinary) / $count >= .8;
    }

    /** @return array<string, mixed> */
    private static function merge(array $config, array $overrides): array
    {
        $overrides = array_intersect_key($overrides, $config);
        $overrides['clues'] = ($overrides['clues'] ?? []) + $config['clues'];
        return array_replace($config, $overrides);
    }

    /** How much of the bell curve is to the left of this place, from 1 to 99. */
    private static function percent(float $place): int
    {
        return max(1, min(99, (int) round(100 * self::area($place))));
    }

    /** The other way around: how many standard deviations from the middle a percentage is. 50 is 0, 84 is about 1. */
    private static function place(float $percent): float
    {
        $target = max(1.0, min(99.0, $percent)) / 100;
        [$low, $high] = [-3.0, 3.0];
        for ($i = 0; $i < 30; $i++) {
            $middle = ($low + $high) / 2;
            [$low, $high] = self::area($middle) < $target ? [$middle, $high] : [$low, $middle];
        }
        return ($low + $high) / 2;
    }

    /** The normal distribution (Abramowitz and Stegun 26.2.17), good to seven decimal places. */
    private static function area(float $place): float
    {
        $t = 1 / (1 + .2316419 * abs($place));
        $tail = exp(-$place * $place / 2) / sqrt(2 * M_PI)
            * $t * (.319381530 + $t * (-.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));
        return $place > 0 ? 1 - $tail : $tail;
    }
}
