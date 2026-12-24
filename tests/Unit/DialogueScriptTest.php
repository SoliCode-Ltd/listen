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
}
