<?php
/**
 * How messages are scored. Every number is a percentage: how likely spam would be if that were all you knew.
 * 50 changes nothing, 83 is suspicious, 25 is reassuring.
 *
 * To change something, copy the lines you want into config/score.local.php, which Git ignores. If your settings live in a
 * database, pass them to Score::judge() (or, in WordPress, the term13_nocaptcha_score_config filter) in this same shape.
 */
declare(strict_types=1);

return [
    // How strict to be, in standard deviations. -1.5 is strict, 0 is balanced, 1.5 is loose.
    // At 0, below 40% is delivered, 40% to 60% is ham (held for a person to look at), and above that is spam.
    'tolerance' => 0.0,
    // How wide the ham in the middle is, also in standard deviations. Wider means more to look through and fewer mistakes.
    'ham_width' => 0.5,

    // What people and programs do. Your version only needs the ones you change.
    'clues' => [
        'human_pace' => 25,       // Typed, and took a believable amount of time.
        'real_sentences' => 25,   // Several ordinary words in a row.
        'keyboard_mash' => 55,    // asdf, qwerty. There is probably a company called that.
        'link' => 67,
        'many_links' => 85,
        'scattered_dots' => 80,   // n.a.m.e.x@gmail.com is the same inbox as namex@gmail.com.
        'late_message_edit' => 75,
        'repeated_message' => 93,
        'too_fast' => 95,
        'odd_word' => 85,         // The name or the message is random letters.
        'untyped' => 95,          // The script ran, and nobody typed, pasted, or dictated a message.
        'webdriver' => 95,        // The browser says a program is driving it.
        'gibberish' => 98,        // The name and the message are both random letters.
        'instant' => 99,          // Sent within a second or so. Nobody reads that fast.
        'trap' => 99,             // Filled in something people cannot see.
    ],

    // Words and phrases. Your version replaces this list. Capitals, hyphens and punctuation do not matter.
    // If you sell SEO, 'first page of google' => 20 makes it a good sign.
    'phrases' => [
        'viagra' => 95,
        'online casino' => 95,
        'crypto investment' => 83,
        'first page of google' => 83,
    ],

    // Email addresses: a provider, or an ending. Your version replaces this list. The most specific line wins.
    // Only work locally? '.??' => 92 covers every two-letter (country) ending without a line of its own, and '.us' => 50 or
    // '.co' => 50 lets one back in.
    'addresses' => [
        // Normal for a person, unusual for a company.
        'gmail.com' => 60, 'googlemail.com' => 60, 'yahoo.com' => 60, 'hotmail.com' => 60, 'outlook.com' => 60,
        'live.com' => 60, 'msn.com' => 60, 'aol.com' => 60, 'icloud.com' => 60, 'me.com' => 60, 'mail.com' => 60,
        'gmx.com' => 60, 'proton.me' => 60, 'protonmail.com' => 60, 'pm.me' => 60, 'yandex.com' => 60,
        '.ru' => 97,
    ],
];
