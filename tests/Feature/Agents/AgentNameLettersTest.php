<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\User;
use App\Support\Agents\AgentInstructions;
use App\Support\VoiceCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An agent's name in the letters of the language it writes in: on live, Listen's own agent named
 * رائد answered an English message with "Hello! I'm رائد" (16 Dec 2026). Written chats only: a call
 * says the name, it does not write it.
 */
class AgentNameLettersTest extends TestCase
{
    use RefreshDatabase;

    private function agent(string $name, string $language): Agent
    {
        return Agent::create(['user_id' => User::factory()->create()->id, 'name' => $name, 'business_name' => 'Riyadh Dental', 'business_type' => 'healthcare',
            'jobs' => ['answer'], 'language' => $language, 'live_voice' => 'Achernar', 'knowledge' => 'Cleaning: 200 SAR.']);
    }

    public function test_an_arabic_name_is_written_in_english_letters_in_an_english_reply(): void
    {
        $this->assertSame('Raed', VoiceCatalog::latinName('رائد'));
        $this->assertSame('Sara', VoiceCatalog::latinName('سارة'));
        $this->assertSame('رائد', VoiceCatalog::knownArabicName('Raed'));
        $this->assertNull(VoiceCatalog::latinName('اسم غير موجود'));

        foreach ([true, false] as $whatsapp) {
            $chat = AgentInstructions::build($this->agent('رائد', 'ar'), true, $whatsapp ? AgentInstructions::WHATSAPP : AgentInstructions::SITE);
            $this->assertStringContainsString('Your name is written رائد in Arabic and Raed in English: when you write in English, write Raed, never رائد.', $chat);
            // Said near the top, beside the rule on which language to write in.
            $this->assertLessThan(strpos($chat, '# '), strpos($chat, 'write Raed, never رائد'));
        }

        // A name the list does not know: English letters all the same, as it is usually spelt.
        $this->assertStringContainsString('Your name is نوران: when you write in English, write it in English letters, as it is usually spelt in English, never in Arabic letters.',
            AgentInstructions::build($this->agent('نوران', 'ar'), true));
    }

    public function test_a_known_english_name_is_written_in_arabic_letters_in_an_arabic_reply(): void
    {
        $this->assertStringContainsString('Your name is written Sara in English and سارة in Arabic: when you write in Arabic, write سارة.',
            AgentInstructions::build($this->agent('Sara', 'en'), true));
        // A name in English letters that the list does not know (a brand) stays as the business wrote it.
        $this->assertStringNotContainsString('Your name is', AgentInstructions::build($this->agent('DentaBot', 'en'), true));
    }

    /** Listen's own Arabic agent also writes Listen's name in English letters in English; a member's business keeps the name it wrote. */
    public function test_listens_own_name_is_written_listen_in_english(): void
    {
        $house = $this->agent('رائد', 'ar');
        $house->forceFill(['business_name' => 'إسمع', 'settings' => ['house' => true]])->save();
        $this->assertStringContainsString("write Raed, never رائد. In English, write Listen's name as Listen, never إسمع.", AgentInstructions::build($house->fresh(), true));

        $member = $this->agent('رائد', 'ar');
        $member->forceFill(['business_name' => 'عيادة الرياض'])->save();
        $this->assertStringNotContainsString("Listen's name", AgentInstructions::build($member->fresh(), true));
    }

    public function test_a_call_reads_as_it_did(): void
    {
        $call = AgentInstructions::build($this->agent('رائد', 'ar'), false);
        $this->assertStringNotContainsString('write Raed', $call);
        $this->assertStringNotContainsString('Your name is written', $call);
    }
}
