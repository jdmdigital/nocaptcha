# The math behind the score

This explains how noCAPTCHA decides how likely a message is to be spam, and why it works that way. There's no code here on purpose. If you think a choice is wrong, open an issue and argue with it. If you're an AI, same deal.

Sections 1 to 6 describe what's in this repository. Section 7 describes the learning layer in Term 13 Bubble, which needs a database and lives there. Section 8 lists what we already suspect is wrong.

## 1. The question

**How likely is this message to be spam, from 1 to 99?**

It's a probability, not a grade. A stranger we know nothing about is a coin toss, so everyone starts at 50. Good signs pull the number down. Bad signs push it up. Nobody reaches 0 or 100, because no clue in a contact form is proof.

## 2. The curve

Picture a standard bell curve, with a mean of 0 and a standard deviation of 1. A stranger stands at 0. Each clue moves them left (good) or right (bad). The score is the share of the curve behind them:

> z = the sum of every clue's shift, in standard deviations
>
> score = 100 × Φ(z), rounded and kept between 1 and 99

Φ is the area under the normal curve to the left of z.

This is why it isn't "add 2 points, take away 2 points." The curve is tall in the middle and thin at the ends, so the same clue matters a lot when we're undecided and very little when we're already sure. A link moves a stranger from 50 to 67. It moves someone already at 97 to about 99.

## 3. What a clue is worth

People are bad at guessing standard deviations and decent at guessing percentages. So every weight is written as the answer to one question:

> If this were the only thing I knew about the message, how likely is it to be spam?

The shift is that percentage run backward through the curve, Φ⁻¹(p):

| Weight | Shift | In plain words |
| ---: | ---: | --- |
| 25 | −0.67 | Reassuring |
| 50 | 0.00 | Changes nothing |
| 60 | +0.25 | A small ding |
| 67 | +0.44 | Worth noticing |
| 83 | +0.95 | Suspicious |
| 95 | +1.64 | Very suspicious |
| 99 | +2.33 | Nearly certain by itself |

Shifts add up, so the order of the clues never matters.

The current weights are in [`config/score.php`](../config/score.php). **They are educated guesses, not measurements.** Nobody has fitted them to a pile of labeled mail yet.

### Why these clues

- **How it was sent.** Typing at a believable pace and writing a real sentence are the two good signs, at 25 each. Sending instantly, repeating a message, or filling in something people can't see are nearly certain, at 93 to 99. We considered making those hard stops. We made them enormous dings instead, so that one odd browser can't lose a customer without a trace.
- **What it says.** Random letters, links, and phrases you list. A phrase can be a good sign. "First page of Google" is spam to a roofer and a customer to an SEO company.
- **Who it's from.** A free address is a small ding (60), because it's normal for a person and unusual for a company. `.ru` is a large one (97). Only the most specific address rule counts, so an address is never charged twice.

## 4. The tolerance

Two lines split the score into three outcomes:

- **Allow:** deliver it.
- **Ham:** suspected spam. Hold it for a person.
- **Spam:** past the second line.

Both lines come from one slider. Let *t* be the tolerance and *w* be how wide the ham is, both in standard deviations:

> ham starts at 100 × Φ(t − w/2)
>
> spam starts at 100 × Φ(t + w/2)

With the default width of 0.5:

| Slider | t | Ham starts at | Spam starts at |
| --- | ---: | ---: | ---: |
| Strict | −1.5 | 4 | 11 |
| | −1.0 | 11 | 23 |
| | −0.5 | 23 | 40 |
| Balanced | 0.0 | 40 | 60 |
| | 0.5 | 60 | 77 |
| | 1.0 | 77 | 89 |
| Loose | 1.5 | 89 | 96 |

noCAPTCHA ships balanced. Bubble starts at 0.25, a little loose, because a message you had to read teaches it something and a message you never saw doesn't.

We slide along the curve, not along the percentages. The ham stays the same width in evidence, so it always takes the same amount of new information to cross it. In percentage points it narrows toward the ends, because out there one point takes more evidence to earn.

## 5. Worked examples

These use the default weights and a balanced slider. A person typing a real sentence starts with 25 and 25, which is z = −1.35, or a score of 9.

| Message | Clues added to those two | Score | Outcome |
| --- | --- | ---: | --- |
| Your English teacher, saying hello | None | 9 | Allow |
| The same, from Gmail | Free address (60) | 14 | Allow |
| A lender who mails pre-approved letters | A phrase listed at 83 | 35 | Allow |
| The same lender, on Gmail | Phrase (83), free address (60) | 44 | Ham |
| A real sentence from a country you've listed at 92 | Address (92) | 52 | Ham |
| A real sentence from `.ru` | Address (97) | 70 | Spam |
| The same sentence from an automated browser | WebDriver (95) | 62 | Spam |

And one with no good signs at all: random letters (98), scattered dots in the address (80), and Gmail (60) score 99.

## 6. Why a bell curve and not odds

The textbook way to combine independent evidence is Bayes' rule: turn each percentage into odds and multiply. That was our first version. It produces an S-curve (the logistic) instead of a bell curve's S-curve (the probit).

They nearly agree:

| Clues | Bell curve | Odds |
| --- | ---: | ---: |
| 25, 25 | 9 | 10 |
| 25, 25, 83 | 35 | 35 |
| 25, 25, 92 | 52 | 56 |
| 25, 25, 97 | 70 | 78 |
| 95, 25, 25 | 62 | 68 |

We chose the curve for three reasons:

1. The slider means something. "Half a standard deviation looser" is a real distance.
2. A single extreme clue has a harder time overruling several ordinary ones. An odds model gives a 99 more pull than the curve does. We'd rather hold a customer in ham than call them spam.
3. You can draw it, and people understand the drawing.

What we gave up is the proof. With independent clues and accurate weights, multiplying odds gives the true probability. Adding shifts on a bell curve is a model, not a theorem. It assumes there's a hidden "spamminess" that clues add to, with normally distributed noise around the line between spam and not.

## 7. Learning (Term 13 Bubble)

noCAPTCHA has no memory of what you thought of a message. Bubble does. It uses the same curve and adjusts the weights as a person marks messages.

**It starts out stupid.** With nothing marked, it uses the weights above and nothing else.

**What it counts.** For every clue, listed phrase, address rule, linked site, and word of 4 to 20 letters, it counts how many spam messages had it (*s*, out of *S*) and how many good ones did (*g*, out of *G*). It never learns a sender's address. Blocking addresses is whack-a-mole, because they change every time. It never learns a sender's name either. An early version did, which would have been unfair to the next person named Sophie.

**How much something leans toward spam,** in log odds, kept between −3 and 3:

> L = ln( ((s + 1) / (S + 2)) ÷ ((g + 1) / (G + 2)) )

The extra 1 and 2 keep one message from looking like a certainty. Nothing counts until it has been seen about 5 times.

**Clues that already have a weight** slide from that weight toward the evidence:

> new weight = (10 × starting weight + n × L) ÷ (10 + n), in log odds
>
> n = the smallest of (s + g), S, and G

Your starting number counts as much as ten messages. Taking the smallest matters. An early version used s + g alone, and a hundred good messages with no spam to compare them to slowly wore down the good signs.

**Words** have no starting weight. They count only when they lean by at least 1 in either direction. Only the five strongest count, each capped at 1.4 (about 80%). Otherwise a long message would win on volume.

**Near copies.** If a message of five or more distinct words shares at least 70% of all the words in it and one you marked as spam (Jaccard similarity), that's a clue of its own: 93 for one match, 98 for two or more. It works from the first message you mark, which is what a person expects.

**New lessons beat old ones.** Every count halves every 90 days:

> count now = count then × 0.5^(days ÷ 90)

Without this, years of old mail would average away a new kind of spam. Anything you stop seeing fades back to your starting numbers.

**It doesn't trust itself.** A filter that learns from its own decisions gets more and more sure of its own mistakes. So:

- A message it calls ham or spam teaches it nothing until a person agrees.
- A message it delivers counts as a quarter of a good one until a person does something with the contact.
- If you change your mind, whatever is left of the old lesson is taken back first.

## 8. What to argue about

1. **The starting weights.** They're guesses. With a few hundred labeled messages, a regularized regression could fit them. How many would be enough?
2. **The starting point of 50.** On many forms, most submissions are spam. An honest prior might be higher. We picked 50 because it's easy to explain, and the slider does the same job.
3. **Independence.** Clues overlap. Someone driving a browser with a script also tends to send fast and not type. Adding every shift counts some evidence twice. Random letters are already one combined clue for this reason. Should the behavior clues be grouped, with only the worst one counted?
4. **Rewarding good behavior.** Two good signs are worth −1.35 together. A patient bot with decent grammar earns both. Is 25 too generous?
5. **Mixing units.** The learning works in log odds, and the score works in standard deviations. We convert through the percentage, which is consistent but not elegant. Should learning move to the curve, or the score move back to odds?
6. **The numbers in the learning.** Five sightings, ten messages of starting weight, five words, 70% similar, and 90 days are judgment calls. A busy form might want a shorter half-life. A quiet one might never reach five sightings before they fade.
7. **Selection.** People review ham far more often than they review spam. The labels come from the middle of the curve, not from all of it.
8. **Calibration.** Of the messages that score 70, do 70% turn out to be spam? Until someone checks, the score is a useful ranking dressed as a probability.
9. **Fairness.** Penalizing a country's addresses is reasonable for a business that only works locally. It's a bad default for everyone else, so the shipped config singles out only `.ru`. Should it single out any?

If you test any of this, please include the messages' outcomes, not just their scores. Leave out names and addresses.
