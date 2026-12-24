<?php

namespace Tests\Unit;

use App\Support\DialogueScript;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Who says what in a dialogue: speakers' labels found the way people type them. */
class DialogueScriptTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function labels(): array
    {
        return [
            'as asked' => ['أحمد: أهلاً'],
            'a space before the colon' => ['أحمد : أهلاً'],
            'a wide colon' => ['أحمد： أهلاً'],
            'a dash before it' => ['- أحمد: أهلاً'],
            'bold' => ['**أحمد:** أهلاً'],
            'a direction mark pasted with it' => ["\u{200F}أحمد\u{200F}: أهلاً"],
            'no hamza' => ['احمد: أهلاً'],
            'vowel marks' => ['أَحْمَد: أهلاً'],
            'a stretched letter' => ['أحـمد: أهلاً'],
            'a number before it' => ['3. أحمد: أهلاً'],
            'an Arabic number before it' => ['٣- أحمد: أهلاً'],
            'a space inside it' => ['أح مد: أهلاً'],
        ];
    }

    #[DataProvider('labels')]
    public function test_a_label_is_found_however_it_is_typed(string $line): void
    {
        $this->assertSame('أحمد: أهلاً', DialogueScript::canonical($line, ['أحمد', 'منى']));
    }

    public function test_names_in_latin_letters_are_found_in_any_case_and_a_marked_name_from_plain_letters(): void
    {
        $this->assertSame("Sara: Hi: there\nOmar: Yes", DialogueScript::canonical("SARA: Hi: there\nomar : Yes", ['Sara', 'Omar']));
        $this->assertSame('أحْمَد: أهلاً', DialogueScript::canonical('احمد: أهلاً', ['أحْمَد']));
    }

    public function test_a_name_inside_a_line_or_part_of_a_longer_word_is_not_a_label(): void
    {
        foreach (['قال أحمد: أهلاً', 'أحمدي: أهلاً', 'أحمد أهلاً', 'الساعة 10:30'] as $line) {
            $this->assertSame($line, DialogueScript::canonical($line, ['أحمد']));
        }
    }

    public function test_names_that_differ_only_in_a_hamza_stay_two_people(): void
    {
        $turns = DialogueScript::turns("امل: واحد\nأمل: اثنان", ['أمل', 'امل']);
        $this->assertSame(['امل', 'أمل'], array_column($turns, 'speaker'));
    }

    public function test_a_line_without_a_name_goes_on_with_its_speaker(): void
    {
        $turns = DialogueScript::turns("سلطان: أهلاً\nكيف الحال؟\n\nنورة: بخير", ['سلطان', 'نورة']);
        $this->assertSame([['سلطان', "أهلاً\nكيف الحال؟"], ['نورة', 'بخير']], array_map(fn (array $t): array => [$t['speaker'], $t['text']], $turns));
    }

    public function test_who_speaks_leaves_out_a_speaker_with_no_words(): void
    {
        $this->assertSame(['سلطان'], DialogueScript::speaking("سلطان: أهلاً\nنورة: [غاضب]", ['سلطان', 'نورة']));
        $this->assertSame([], DialogueScript::speaking('أهلاً وسهلاً', ['سلطان', 'نورة']), 'words before any name are nobody\'s');
    }

    public function test_a_translation_changes_the_words_and_keeps_the_names(): void
    {
        $this->assertSame("سلطان: HELLO\nنورة: FINE", DialogueScript::mapWords("سلطان : hello\nنورة: fine", ['سلطان', 'نورة'], fn (string $t): string => strtoupper($t)));
    }

    public function test_a_sound_or_mood_beside_the_name_is_said_by_that_speaker(): void
    {
        $names = ['سلطان', 'نورة'];
        $this->assertSame("سلطان: <ضحكة> ضحكتني\nنورة: [happily] وأنا\nسلطان: [غاضب] بس", DialogueScript::canonical("<ضحكة> سلطان: ضحكتني\n2) [happily] نورة: وأنا\nسلطان [غاضب]: بس", $names));
    }

    public function test_stars_the_speaker_says_stay(): void
    {
        foreach (['Sara: *888# is the code' => 'Sara: *888# is the code', 'Sara: *bold* x' => 'Sara: *bold* x', '**Sara:** *bold* x' => 'Sara: *bold* x', '**Sara**: hi' => 'Sara: hi'] as $line => $written) {
            $this->assertSame($written, DialogueScript::canonical($line, ['Sara']));
            $this->assertSame($written, DialogueScript::canonical($written, ['Sara']), 'read again, it stays');
        }
    }

    public function test_a_name_with_or_without_its_space_and_in_either_digits(): void
    {
        $this->assertSame('عبدالله: أهلاً', DialogueScript::canonical('عبد الله: أهلاً', ['عبدالله', 'نورة']));
        $this->assertSame('عبد الله: أهلاً', DialogueScript::canonical('عبدالله: أهلاً', ['عبد الله', 'نورة']));
        $this->assertSame("متحدث 1: هلا\nمتحدث 2: أهلاً", DialogueScript::canonical("متحدث ١: هلا\nمتحدث ٢: أهلاً", ['متحدث 1', 'متحدث 2']));
    }

    public function test_a_name_typed_with_its_colon_finds_its_lines(): void
    {
        $names = ['سارة:', 'أحمد'];
        $script = DialogueScript::canonical("سارة: كيفك\nأحمد: تمام", $names);
        $this->assertSame([['سارة:', 'كيفك'], ['أحمد', 'تمام']], array_map(fn (array $t): array => [$t['speaker'], $t['text']], DialogueScript::turns($script, $names)));
        $this->assertSame($names, DialogueScript::speaking($script, $names));
    }

    public function test_a_speaker_who_only_laughs_speaks(): void
    {
        $this->assertSame(['سلطان', 'نورة'], DialogueScript::speaking("سلطان: سمعت النكتة؟\nنورة: [ضحك]", ['سلطان', 'نورة']));
        $this->assertSame(['سلطان'], DialogueScript::speaking("سلطان: سمعت النكتة؟\nنورة: [calm] ...", ['سلطان', 'نورة']));
    }

    public function test_an_aside_in_round_brackets_beside_the_name_is_not_said(): void
    {
        $names = ['سلطان', 'منى'];
        $this->assertSame("منى: [ضحك] والله\nمنى: [بصوت منخفض] قول\nمنى (1): لا", DialogueScript::canonical("منى (ضحك): والله\n(بصوت منخفض) منى: قول\nمنى (1): لا", $names));
        $script = "علي (الأب): هلا\nعلي (الابن): أهلين\nعلي: نعم";
        $this->assertSame($script, DialogueScript::canonical($script, ['علي', 'علي (الأب)', 'علي (الابن)']));
        $this->assertSame("سلطان: أهلاً\nمنى: أهلاً بيك", DialogueScript::canonical("**1. سلطان:** أهلاً\n**2. منى:** أهلاً بيك", $names));
    }
}
