<?php

namespace App\Support;

use App\Models\SiteSetting;

/**
 * The ready texts under the studio's text box, for a member on the free plan who has not written one
 * yet: one in each language, in the admin's words (Admin → Site Settings) or these.
 */
final class SampleTexts
{
    /** Premium voices follow the studio's tags: [delivery] from that point on, <sound> where it happens. */
    private const PREMIUM = [
        'ar' => '[هادئ] بقالك قد إيه بتقول هبدأ؟ <ضحكة خفيفة> كل مرة تقول… بكرة. <تنهيدة> بس بكرة دي مش بتيجي. <وقفة قصيرة> [دافئ] مش محتاج تبقى جاهز مية في المية… ابدأ بس، والباقي هييجي.',
        'en' => "[calm] How long have you been telling yourself you'll start? <chuckle> Every time you say… tomorrow. <sigh> But tomorrow never comes. <short pause> [warm] You don't need to be completely ready… Just start, and the rest will follow.",
    ];

    /** Standard voices read every character, so theirs are plain sentences. */
    private const STANDARD = [
        'ar' => 'منذ متى وأنت تقول لنفسك إنك ستبدأ؟ في كل مرة تقول: غداً. لكن الغد لا يأتي أبداً. لست بحاجة إلى أن تكون مستعداً تماماً. ابدأ فقط، وسيأتي الباقي.',
        'en' => "How long have you been telling yourself you'll start? Every time, you say: tomorrow. But tomorrow never comes. You don't need to be completely ready. Just start, and the rest will follow.",
    ];

    /** @return array{ar: string, en: string} */
    public static function for(string $voiceTier): array
    {
        $premium = $voiceTier === VoiceTier::HD;
        $texts = [];
        foreach ($premium ? self::PREMIUM : self::STANDARD as $language => $default) {
            $written = trim((string) SiteSetting::get(($premium ? 'demo_sample_' : 'demo_sample_standard_').$language, ''));
            $texts[$language] = $written !== '' ? $written : $default;
        }

        return $texts;
    }
}
