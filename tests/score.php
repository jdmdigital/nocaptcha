<?php
declare(strict_types=1);

use NoCaptcha\Score;

require dirname(__DIR__) . '/src/Score.php';

function check(string $what, mixed $got, mixed $want): void
{
    if ($got !== $want) {
        throw new RuntimeException("$what: " . json_encode($got) . ' instead of ' . json_encode($want));
    }
}

/** Score one message sent by someone (or something) that behaves as described. */
function score(string $name, string $message, string $email = 'pat@example.com', int $seconds = 60, bool $typed = true, array $reasons = [], array $extra = []): int
{
    $post = ['nc_token' => '1000.x.y', 'nc_edit_ms' => $typed ? '4000' : ''];
    $clues = Score::clues(['reasons' => $reasons], $post, $name, $message, $email, 1000 + $seconds);
    return Score::combine(array_intersect_key(Score::config()['clues'], array_flip($clues)) + $extra)['score'];
}

check('a stranger', Score::combine([])['score'], 50);
check('nothing is certain', [Score::combine(['a' => 100, 'b' => 100])['score'], Score::combine(['a' => 0, 'b' => 0])['score']], [99, 1]);
check('50 changes nothing', Score::combine(['link' => 67, 'x' => 50])['score'], 67);
check('one standard deviation is 84', Score::combine(['x' => 84.134])['steps'], [['clue' => 'x', 'score' => 84]]);
check('two is 98', Score::combine(['x' => 84.134, 'y' => 84.134])['score'], 98);
check('balanced, strict, loose', [Score::lines(0, .5), Score::lines(-1.5, .5), Score::lines(1.5, .5)], [[40, 60], [4, 11], [89, 96]]);
check('the lines never cross', Score::lines(0, 0), [50, 51]);
check('order does not matter', Score::combine(['a' => 80, 'b' => 25])['score'], Score::combine(['b' => 25, 'a' => 80])['score']);

check('your English teacher', score('Ms. Lee', 'Hey, I have not seen you since high school. How are you?'), 9);
check('a lender with a real job', score('Pat', 'We mail 400 pre-approved letters a week by hand. Can you fix that?', extra: ['pre approved' => 83]), 35);
check('a short hello', score('Pat', 'Call me please'), 25);
check('a real person sharing a link', score('Pat', 'Our site is https://example.com and it needs some help.'), 18);
check('a pitch', score('Pat', 'You are pre-approved! https://example.com', seconds: 3, reasons: ['fast_submit'], extra: ['pre approved' => 83]) >= 95, true);
check('half a second is not a person', score('Pat', 'We would like to talk about our invoices.', seconds: 0, reasons: ['fast_submit']) >= 90, true);
check('random letters from a patient bot', score('ZEzcSWASwSbcYvodIQw', 'nOZjtIRKxAwLeMzMeXgHrRUx', 'n.a.m.e.s.78@gmail.com') >= 95, true);
check('a script that skipped the page', score('Pat', 'Hello, nice site you have over here.', typed: false) >= 60, true);
check('ASDF by itself is a ding', Score::combine(['keyboard_mash' => Score::config()['clues']['keyboard_mash']])['score'], 55);
check('a company called ASDF', score('ASDF Roofing', 'We would like to talk about our invoices.') < 40, true);
check('sentences in Spanish', in_array('real_sentences', Score::textClues('Ana', 'Necesitamos ayuda para conectar dos sistemas'), true), true);

foreach (['McDonald', 'JobNimbus', 'DeShawn', 'Nguyễn', 'Krzysztof', 'Schwarzschild', 'O’Shaughnessy', 'AcquisitionStudio', 'HVAC', '田中さん', ''] as $word) {
    check("real word $word", Score::isRandom($word), false);
}
check('the lines', array_map(static fn (int $s): string => Score::decide($s, 40, 60), [39, 40, 59, 60]), ['allow', 'ham', 'ham', 'spam']);
check('your own lines', [Score::decide(45, 10, 90), Score::decide(45, 46, 65)], ['ham', 'allow']);

// Your own rules.
$mine = Score::config(['tolerance' => .5, 'clues' => ['link' => 50], 'phrases' => ['pre approved' => 83], 'nonsense' => 1]);
check('override a line, a clue, and a list', [$mine['ham_width'], $mine['tolerance'], $mine['clues']['link'], $mine['clues']['trap'], $mine['phrases'], isset($mine['nonsense'])], [0.5, 0.5, 50, 99, ['pre approved' => 83], false]);
check('whole phrases only', [Score::phrases('You are PRE-APPROVED!', $mine['phrases']), Score::phrases('The prepress approved it', $mine['phrases'])], [['pre approved' => 83], []]);
check('rules as text', Score::parseRules("Pre approved = 83%\n\nviagra\nfirst page of google=20"), ['pre approved' => 83, 'viagra' => 83, 'first page of google' => 20]);
check('and back', Score::parseRules(Score::formatRules(Score::config()['addresses'])), Score::config()['addresses']);
$local = Score::config()['addresses'] + ['.??' => 92, '.co' => 50, '.me' => 50];
foreach (['pat@gmail.com' => 'gmail.com', 'pat@proton.me' => 'proton.me', 'pat@studio.me' => '.me', 'pat@studio.co' => '.co', 'pat@firm.co.uk' => '.??', 'pat@firm.fr' => '.??', 'pat@mail.ru' => '.ru', 'pat@firm.com' => null, 'pat@notgmail.com' => null, 'pat' => null, '' => null] as $address => $rule) {
    check("address $address", array_key_first(Score::address($address, $local)), $rule);
}
$post = ['nc_token' => (time() - 60) . '.x.y', 'nc_edit_ms' => '4000'];
check('a token that looks like 10e5', Score::clues([], ['nc_token' => '1000.10e5.y', 'nc_edit_ms' => '4000'], '', '', '', 1060), ['human_pace']);
$pitch = 'We will put you on the first page of Google, see https://example.com today.';
check('all in one', Score::judge([], $post, 'Pat', $pitch, 'pat@mail.ru')['decision'], 'spam');
check('an SEO business', Score::judge([], $post, 'Pat', $pitch, 'pat@example.com', ['phrases' => ['first page of google' => 20]])['decision'], 'allow');

echo "noCAPTCHA score checks passed.\n";
