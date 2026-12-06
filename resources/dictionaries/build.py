#!/usr/bin/env python3
"""
Rebuilds the word lists in this folder. Run it only when the lists need to change:

    python3 build.py <folder holding the three source files>

Sources (download them into one folder first):
  enable1.txt   ENABLE word list, public domain
                https://raw.githubusercontent.com/dolph/dictionary/master/enable1.txt
  count_1w.txt  word counts from the web, used only to judge how common a word is
                https://norvig.com/ngrams/count_1w.txt
  en_50k.txt    word counts from film subtitles, used the same way
                https://raw.githubusercontent.com/hermitdave/FrequencyWords/master/content/2018/en/en_50k.txt

What it writes:
  valid/N.txt         every English word of N letters (3 to 10), sorted, one per line.
                      A guess is accepted if it is in here. Fixed-width lines, so the
                      server finds a word by binary search without loading the file.
  common.php          everyday words by length (4 to 10): what Hangman asks for.
  word_race.php       five-letter everyday words: what Word Race hides.

A word is "everyday" when both frequency lists rank it high. That removes the rare
dictionary words; BLOCKED and NOT_ANSWERS remove what should never be an answer.
"""
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))

# Never an answer, at any length: any word containing one of these.
BLOCKED_PARTS = [
    'fuck', 'shit', 'bitch', 'cunt', 'cock', 'dick', 'penis', 'vagin', 'pussy', 'whore', 'slut', 'porn',
    'sex', 'nigg', 'fagg', 'bastard', 'piss', 'boob', 'semen', 'sperm', 'horny', 'nazi', 'suicid', 'murder',
    'rapist', 'genocid', 'tortur', 'corpse', 'orgasm', 'erotic', 'nude', 'naked', 'breast', 'nipple', 'damn',
    'crap', 'arse', 'wank', 'tits', 'heroin', 'cocaine', 'opium', 'incest', 'molest', 'pervert', 'prostitut',
    'hooker', 'stripper', 'condom', 'genital', 'testic', 'scrotum', 'rectum', 'urine', 'feces', 'vomit',
    'retard', 'slave', 'lynch', 'hitler', 'terroris', 'massacre', 'abortion', 'fetus', 'kinky', 'spank',
]
BLOCKED_WORDS = set('''
anal anus rape raped rapes ass asses butt butts fag fags gay gays homo homos hell kill kills killed killer
dead death dying die dies died gun guns bomb bombs drug drugs drunk booze beer beers wine wines vodka
whisky whiskey liquor poop turd fart farts tit hoe hoes hooker perv negro gypsy queer dyke spic chink
cancer tumor ulcer aids herpes idiot moron stupid dumb fatty fatso thong booty panty panties bra bras
'''.split())

# Five-letter words that are common but make a poor Word Race answer:
# names, places, slang, crude or grim words.
NOT_ANSWERS = set('''
ariel belle benny billy bobby bowel brent brock buffy burke butch chang chemo chevy chick chico chile china
colin congo costa cupid cutie devon dolly donna dutch erica fanny fritz garth gemma ginny greek harem harry
henry hogan homer honda japan jenny jerry jesse jimmy jones judas kappa kelly kerry lacey laura lewis liang
logan louie louis lupin marge maria moira molly monte nancy nelly paddy paris pasha patsy patty pedro penal
perry peter prick ralph randy riley roger roman romeo rowan sally santo serge shalt shawn sheik shiva silva
sissy smith suing swain swiss tammy terry tesla texas thine tommy trans tramp trump wally weber welsh willy
woody yahoo hallo gimme recon pagan mecca bible abuse slain corps fella mamma momma mommy daddy hubby terra
aloha amigo padre voila howdy yikes goody ducky girly lefty telly teeny sarge sully stein drake morse
'''.split())

# Names and places that slip through as lower-case dictionary words.
NAMEY = set('''
china japan texas paris congo chile welsh swiss dutch greek roman french german jersey jordan turkey
'''.split())


def load(folder):
    words = set(w.strip().lower() for w in open(os.path.join(folder, 'enable1.txt')) if w.strip().isalpha())
    web = {line.split('\t')[0]: i for i, line in enumerate(open(os.path.join(folder, 'count_1w.txt')))}
    subs = {line.split(' ')[0]: i for i, line in enumerate(open(os.path.join(folder, 'en_50k.txt')))}
    names = set()
    if os.path.exists('/usr/share/dict/propernames'):
        names = set(n.strip().lower() for n in open('/usr/share/dict/propernames'))
    return words, web, subs, names


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    words, web, subs, names = load(sys.argv[1])

    def inflected(w):
        """A plural or a past tense of a shorter word: fair to type, dull to be asked for."""
        if w.endswith('s') and not w.endswith('ss'):
            if w[:-1] in words or (w.endswith('es') and w[:-2] in words) or (w.endswith('ies') and w[:-3] + 'y' in words):
                return True
        if w.endswith('ed'):
            if w[:-2] in words or w[:-1] in words or (len(w) > 4 and w[-3] == w[-4] and w[:-3] in words):
                return True
        return False

    def clean(w):
        if w in BLOCKED_WORDS or w in NAMEY or any(part in w for part in BLOCKED_PARTS):
            return False
        # A first name is kept only when it is also a very common ordinary word (mark, rose, hope).
        return not (w in names and web.get(w, 10 ** 9) > 2500)

    def everyday(w, web_limit, subs_limit):
        return web.get(w, 10 ** 9) < web_limit and subs.get(w, 10 ** 9) < subs_limit

    os.makedirs(os.path.join(HERE, 'valid'), exist_ok=True)
    for length in range(3, 11):
        chosen = sorted(w for w in words if len(w) == length)
        with open(os.path.join(HERE, 'valid', f'{length}.txt'), 'w', newline='\n') as out:
            out.write(''.join(w + '\n' for w in chosen))
        print(f'valid/{length}.txt  {len(chosen)}')

    common = {
        length: sorted(w for w in words if len(w) == length and not inflected(w) and clean(w) and everyday(w, 50000, 20000))
        for length in range(4, 11)
    }
    write_php('common.php', 'Everyday English words by length. Hangman picks its words from here.', common)
    print('common.php ', {k: len(v) for k, v in common.items()}, sum(len(v) for v in common.values()))

    race = sorted(
        w for w in words
        if len(w) == 5 and not inflected(w) and clean(w) and w not in NOT_ANSWERS and everyday(w, 45000, 16000)
    )
    write_php('word_race.php', 'Five-letter everyday words. Word Race hides one of these each game.', race)
    print('word_race.php ', len(race))


def write_php(name, about, data):
    def block(items, indent):
        lines, line = [], indent
        for item in items:
            piece = f"'{item}', "
            if len(line) + len(piece) > 118:
                lines.append(line.rstrip())
                line = indent
            line += piece
        lines.append(line.rstrip())
        return '\n'.join(lines)

    with open(os.path.join(HERE, name), 'w', newline='\n') as out:
        out.write(f"<?php\n\n/**\n * {about}\n * Written by build.py in this folder: change that, not this file.\n */\n\nreturn [\n")
        if isinstance(data, dict):
            for key, items in data.items():
                out.write(f"    {key} => [\n{block(items, '        ')}\n    ],\n")
        else:
            out.write(block(data, '    ') + '\n')
        out.write('];\n')


if __name__ == '__main__':
    main()
