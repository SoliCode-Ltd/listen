<?php

namespace App\Support\Agents;

use App\Models\Plan;
use App\Services\Billing\ExtraCredits;
use App\Support\Credits;
use App\Support\DialogueSpeakers;
use App\Support\Pronunciations;
use App\Support\StudioFacts;
use App\Support\Transcription\TranscriptionSettings;
use App\Support\TtsStudioConfig;
use App\Support\VideoDubbing;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;

/**
 * The how-to guide Listen's own agents (Raed and Sara) answer from: every part of the site, step by
 * step, with the names of pages, tabs and buttons taken from the site's own language files ([[key]]
 * below becomes that label in the guide's language), and each tool described only while it is
 * really open to members on the live site (the same switches the dashboard reads). It names only
 * what the website names, as CLAUDE.md's twelfth exception allows (HouseAgent::NEVER_NAME): the
 * ways to pay (card, Apple Pay, Google Pay, and in Egypt InstaPay and Vodafone Cash) and the phone
 * apps' stores (App Store, Google Play). Never the AI models or the technology behind Listen, or
 * any other company; sign-in providers are described generically.
 */
final class HouseGuide
{
    public static function for(string $language): string
    {
        $ar = $language === 'ar';
        $open = self::open();
        $parts = [];
        foreach (self::sections($ar, $open) as $gate => $text) {
            if (! str_contains($gate, ':') || ($open[explode(':', $gate, 2)[0]] ?? false)) {
                $parts[] = trim($text);
            }
        }

        return self::labels(implode("\n\n", $parts), $ar ? 'ar' : 'en');
    }

    /**
     * Which tools are open to members on this site right now.
     *
     * @return array<string, bool>
     */
    public static function open(): array
    {
        return [
            'agents' => rescue(fn () => AgentAccess::audience() === AgentAccess::AUDIENCE_EVERYONE, false, false),
            'cloning' => rescue(fn () => VoiceCloningAccess::audience() === VoiceCloningAccess::AUDIENCE_EVERYONE
                && Plan::query()->subscriptionPlans()->where('is_active', true)->where('voice_cloning_enabled', true)->exists(), false, false),
            'design' => rescue(fn () => VoiceDesign::audience() === 'everyone' && VoiceDesign::anyPlanIncludes(), false, false),
            'dubbing' => rescue(fn () => VideoDubbing::audience() === 'everyone', false, false),
            'stt' => rescue(fn () => TranscriptionSettings::audience() === 'everyone', false, false),
            'extra' => rescue(fn () => ExtraCredits::enabled(), false, false),
            'pron' => rescue(fn () => Pronunciations::enabled(), false, false),
        ];
    }

    /** [[group.key]] → that label in the language, in quotes, without markup. Unknown keys stay as they are (a test catches them). */
    private static function labels(string $text, string $locale): string
    {
        return (string) preg_replace_callback('/\[\[([a-z0-9_.]+)\]\]/i', function (array $m) use ($locale): string {
            $label = trans($m[1], [], $locale);
            if (! is_string($label) || $label === $m[1]) {
                return $m[0];
            }
            $label = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($label))) ?? '');

            return $locale === 'ar' ? '«'.$label.'»' : '"'.$label.'"';
        }, $text);
    }

    /**
     * The guide's sections. A key with "gate:" is kept only while that tool is open.
     *
     * @param  array<string, bool>  $open
     * @return array<string, string>
     */
    private static function sections(bool $ar, array $open): array
    {
        $second = Credits::PER_SECOND;
        $minute = number_format(Credits::PER_MINUTE);
        // Whether a member's own designed or cloned voice can be a dialogue's speaker (the sentence says which).
        $ownSpeakers = StudioFacts::ownVoicesInDialogue($ar ? 'ar' : 'en');
        $ownSpeakers = $ownSpeakers === '' ? '' : ' '.$ownSpeakers;
        $turns = DialogueSpeakers::MOST_TURNS;
        $words = Pronunciations::LIMIT;
        // What the Arabic dialect starts on (TTS settings).
        $startAr = TtsStudioConfig::dialectByCountry() ? 'يبدأ الاستوديو بلهجة بلد العضو، وبالفصحى خارج البلاد العربية' : 'الافتراضي [[ui.dashboard.dialect_auto]]';
        $startEn = TtsStudioConfig::dialectByCountry() ? 'the studio starts on the dialect of the member\'s own country, and on Modern Standard Arabic outside the Arab countries' : 'default [[ui.dashboard.dialect_auto]]';

        if ($ar) {
            return [
                'rules' => <<<'TXT'
                # دليل استخدام إسمع (خطوة بخطوة)
                - هذا الدليل هو المرجع لكل سؤال عن طريقة استخدام الموقع. الأسماء بين «» هي أسماء الصفحات والأزرار كما تظهر في الموقع العربي.
                - ما ليس في هذا الدليل أو في تفاصيل الباقات لا يُخترع: يُقال إنك غير متأكد، ويُعرض أن يتواصل الفريق مع العميل.
                - الأسعار والدقائق والحدود تُقرأ من قسم الباقات في هذه المعلومات فقط، ولا تُقدَّر.
                TXT,
                'account' => <<<'TXT'
                # الحساب: التسجيل والدخول
                - إنشاء حساب مجاني: من الأعلى [[ui.nav.get_started]] أو [[ui.nav.sign_in]] ثم إنشاء حساب. إما بأزرار الدخول السريع أعلى الصفحة، أو بالبريد: الاسم والبريد وكلمة مرور من 8 أحرف على الأقل، ثم [[ui.auth.create_account]]. البريد المؤقت لا يُقبل، والبريد المسجَّل من قبل لا يُسجَّل مرة ثانية.
                - الحساب الجديد يبدأ على الباقة المجانية ويدخل مباشرة.
                - تأكيد البريد: من سجّل بالبريد وكلمة المرور تصله رسالة فيها [[ui.verify_email.mail_button]]. الرابط صالح 3 أيام. قبل التأكيد لا تعمل الأحرف المجانية ولا الرصيد المجاني. لم تصل الرسالة؟ يدخل ويضغط [[ui.verify_email.send_button]] في التنبيه، ويفحص مجلد الرسائل غير المرغوب فيها. من سجّل بزر الدخول السريع بريده مؤكَّد تلقائيًا.
                - الدخول: [[ui.nav.sign_in]]، ثم البريد وكلمة المرور، و[[ui.auth.remember_me]] يُبقيه داخلًا على هذا المتصفح.
                - نسيان كلمة المرور أو تغييرها: في صفحة الدخول [[ui.reset_password.forgot_link]]، ثم البريد و[[ui.reset_password.send_button]]. الرابط يعمل مرة واحدة ولمدة 60 دقيقة. بعد [[ui.reset_password.reset_button]] يخرج الحساب من كل الأجهزة، ثم يدخل بكلمة المرور الجديدة. هذه هي الطريقة الوحيدة لتغيير كلمة المرور.
                - لا توجد صفحة إعدادات للحساب في الموقع. تغيير الاسم أو البريد يكون بمراسلة الفريق من صفحة التواصل، موضوع [[ui.contact.topic_account]].
                - قائمة الاسم في أعلى الصفحة فيها: [[ui.nav.dashboard]]، والفوترة، و[[ui.nav.manage_subscription]]، والأسعار، وإضافة المتصفح، والمطورين، و[[ui.nav.sign_out]].
                - اللغة: قائمة اللغة في أعلى الصفحة (العربية أو الإنجليزية). الوضع الفاتح أو الداكن: زر الشمس والقمر في الأعلى، ويُحفظ في المتصفح نفسه.
                - إيقاف النشرة البريدية: رابط إلغاء الاشتراك أسفل أي نشرة.
                - حذف الحساب: صفحة [[account.delete.title]] (رابطها في سياسة الخصوصية، وفي صفحة التواصل عند اختيار [[ui.contact.topic_delete]]). يُقرأ ما يُحذف وما يُحفظ، ثم تُعلَّم خانة الموافقة و[[account.delete.button]]. الحذف نهائي: الأصوات والنصوص والأصوات المستنسخة والمصمَّمة والوكلاء والرصيد كله. الاشتراك يتوقف فورًا دون استرداد للمدة الباقية. تُحفظ سجلات الدفع فقط لأن القانون يطلبها.
                TXT,
                'studio' => <<<TXT
                # الاستوديو: تحويل النص إلى صوت
                - مكانه: بعد الدخول، [[ui.nav.dashboard]] ثم [[ui.dashboard.generate_new_voice]] (وفي الهاتف تبويب [[ui.dashboard.tab_create]]). في القائمة أيضًا [[ui.dashboard.recent_voices]] و[[ui.dashboard.command_center]] و[[ui.dashboard.plan_and_defaults]].
                - الخطوات:
                  1. اختر [[ui.dashboard.voice_language]]: العربية أو الإنجليزية.
                  2. اكتب النص أو الصقه في المربع، والاسم اختياري. تحت المربع عدّاد الأحرف وتقدير مدة الصوت والرصيد الذي سيُستخدم.
                  3. اختر المتحدث من [[ui.dashboard.library.title]] في اللوحة الجانبية: بحث، وتصفية حسب الجنس والعمر، وزر تشغيل لسماع كل صوت، وقلب لحفظه في [[ui.dashboard.library.favorites]] (حتى 100). أي صوت يتكلم أي لهجة أو لكنة تختارها.
                  4. اضبط الإعدادات (التفاصيل تحت).
                  5. اضغط [[ui.dashboard.generate_voice_now]]. صوت واحد في كل مرة، وبعده ينتظر الزر بضع ثوانٍ.
                  6. يُشغَّل الصوت في [[ui.dashboard.output_title]]، ومنه التنزيل.
                - نوعان من الأصوات: مميزة وعادية. كل باقة تشمل نوعًا واحدًا، ومكتبتها تعرض هذا النوع فقط.
                - مع الأصوات المميزة فقط: [[ui.dashboard.dialect]] للعربية ({$startAr}) أو اللكنة للإنجليزية، و[[ui.dashboard.performance_style]]، و[[ui.dashboard.emotion_tone]]، و[[ui.dashboard.speed]] (من 0.5 إلى 2)، و[[ui.dashboard.pitch]] (من -10 إلى 10)، والوسوم داخل النص من شريط [[ui.dashboard.picker.toolbar_reactions]] و[[ui.dashboard.picker.toolbar_emotions]] و[[ui.dashboard.picker.toolbar_voice]]: الصوت مثل الضحكة يُسمع مرة في مكانه، ووسم الأداء مثل الهدوء يغيّر القراءة من مكانه. الوسوم تُحسب أحرفًا، ونص من وسوم فقط لا يُقبل.
                - [[ui.dashboard.keep_words.title]]: مغلق افتراضيًا، فقد تتغير كلمات قليلة لتبدو طبيعية في اللهجة. عند تشغيله يُقرأ النص كلمة بكلمة وتغيّر اللهجة النُطق فقط. يظهر حين ينطبق (مثل العربية مع لهجة مختارة).
                - [[ui.dashboard.translate_before_speaking]]: في كل الباقات. يترجم النص إلى لغة الصوت ثم ينطقه.
                - [[ui.dashboard.dialogue_mode]]: متحدثان في تسجيل واحد بالأصوات المميزة، في الباقات التي تشمله. لكل متحدث اسم وصوت ولهجة، ويُقرأ كل سطر بصوت صاحبه وبلهجته (مثل سعودي ومصرية في حوار واحد).{$ownSpeakers} يبدأ كل سطر باسم المتحدث ثم نقطتين. مع لهجتين مختلفتين أو صوت خاص بالعضو يتسع التسجيل لما يصل إلى {$turns} دورًا (وتغيّر الشعور داخل السطر يُحسب دورًا آخر)، والأطول يُقسم. زر [[ui.dashboard.dialogue_example_btn]] يكتب مثالًا.
                - [[ui.dashboard.audio_effect]]: يضع الصوت في مكان أو جهاز أو يحسّنه، في الباقات التي تشمله.
                - الخيار غير المشمول في الباقة يظهر باهتًا: في الباقات المدفوعة مع زر يوضح الباقة التي فيها، وفي الباقة المجانية مع سطر يقود إلى صفحة الأسعار.
                - حد النص: لكل باقة أطول نص يُرسل مرة واحدة (المسافات والوسوم تُحسب). النص الأطول يُقسم على أكثر من صوت. النص الطويل يُصنع في الخلفية ويظهر في السجل حين يجهز، والصوت الذي يتعطل يتوقف دون أخذ رصيد.
                - الرصيد: {$second} نقطة رصيد لكل ثانية صوت، أي {$minute} للدقيقة، حسب المدة الحقيقية للصوت الناتج. الصوت الذي يفشل لا يُحتسب. [[ui.dashboard.credits_left_label]] بجانب زر الإنشاء، والتفاصيل في [[ui.dashboard.command_center]].
                - عند نفاد الرصيد يقول الاستوديو ذلك: يُقصَّر النص، أو تُنتظر بداية الشهر الجديد للباقة، أو تُرقّى الباقة. لا تُحسب أي رسوم زائدة أبدًا.
                - التنزيل: زر التنزيل على المشغل أو في السجل، ثم [[ui.scripts.audio_download_as]]. MP3 دائمًا، وأنواع الملفات الأخرى حسب الباقة (مذكورة في تفاصيل كل باقة).
                - بعد ثلاث ثوانٍ من الاستماع يظهر سؤال [[ui.rating.question]]: إبهام لأعلى أو لأسفل، ومع الأسفل سبب اختياري.
                TXT,
                'pron:pron' => <<<TXT
                # النُطق
                - زر [[ui.dashboard.pron.button]] فوق النص: تُختار الكلمة من النص (أو تُكتب)، ثم تُشكَّل حروفها أو تُكتب كما تُسمع، ثم [[ui.dashboard.pron.save]]. الكلمات المحفوظة في [[ui.dashboard.pron.tab_list]] (حتى {$words})، وتُطبَّق على كل صوت جديد: في الاستوديو وإضافة المتصفح وواجهة المطورين. الحفظ مجاني وفي كل الباقات، والأصوات السابقة لا تتغير.
                - ينفع لأسماء الأشخاص والعلامات التجارية والمصطلحات. إذا قال العضو إن كلمة تُنطق خطأ، فهذا هو الحل، دون تشكيل النص كله.
                - الكلمة المحفوظة تُقال بنُطق واحد في كل النصوص. إن كانت تُقرأ بأكثر من طريقة (علم: عِلْم أو عَلَم) واحتاج العضو القراءتين، يشكّلها في النص نفسه في ذلك الموضع، فتشكيل النص هو المعتمد.
                - حين تظهر الكلمة في النص متصلة بحرف قبلها (وكريم، لكريم)، يظهر عند الحفظ خيار لتُقال هي أيضًا كذلك.
                - في اللهجات العامية لا تُنطق حركة الحرف الأخير عادةً، فتُشكَّل الحروف التي قبله.
                TXT,
                'history' => <<<'TXT'
                # السجل والمشاركة
                - [[ui.dashboard.recent_voices]]: كل الأصوات، الأحدث أولًا، مع بحث. قائمة ⋯ في كل صف فيها [[ui.dashboard.history_use_settings]] (يعيد النص والإعدادات للاستوديو)، و[[ui.share.menu]]، و[[ui.dashboard.delete]]. الصوت الفاشل فيه [[ui.dashboard.history_try_again]]. [[ui.dashboard.show_older_voices]] يعرض الأقدم.
                - الحذف لا يمكن التراجع عنه، ولا يعيد رصيد صوت مكتمل.
                - المشاركة: [[ui.share.menu]] ثم [[ui.share.copy_link]]. من يفتح الرابط يسمع الصوت ولا يرى النص ولا اسم صاحبه. [[ui.share.stop]] ينهي الرابط. مدة الرابط هي سطر [[ui.pricing.lines.label_audio_kept]] في بطاقة الباقة.
                TXT,
                'free' => <<<'TXT'
                # الأحرف المجانية
                - لكل عضو على الباقة المجانية أحرف مجانية لمرة واحدة، لا تتجدد، بعد تأكيد البريد الإلكتروني أو رقم الهاتف. تُستخدم في الاستوديو نفسه: [[ui.nav.dashboard]] ثم [[ui.dashboard.generate_new_voice]]، ولا تحتاج إلى بطاقة.
                - كلها بالأصوات المميزة، ومعها خيارات الاستوديو: اللهجة والأسلوب والمشاعر والوسوم والحوار والسرعة. [[ui.demo_invite.sample_ar]] و[[ui.demo_invite.sample_en]] لنص جاهز، ثم [[ui.demo_invite.generate_button]]. ويعرض الاستوديو ما بقي منها: [[ui.demo_invite.left]].
                - الصوت المصنوع بها يُسمع ويُشارك لكن لا يُنزَّل: التنزيل مع أي باقة مدفوعة.
                - هي للشخص الواحد: الحسابات على الجهاز نفسه تتشارك الأحرف نفسها، ولا يعطي حساب جديد أحرفًا جديدة.
                TXT,
                'cloning:cloning' => <<<'TXT'
                # استنساخ الصوت
                - في الباقات التي تشمله (مذكورة في تفاصيل كل باقة): القائمة [[ui.nav.voice_cloning]].
                - الخطوات: [[ui.voice_cloning.step_sample]]: [[ui.voice_cloning.voice_name_label]]، ثم [[ui.voice_cloning.upload_tab]] أو [[ui.voice_cloning.record_tab]] لعينة من 10 إلى 30 ثانية. ثم [[ui.voice_cloning.next_step]]. في [[ui.voice_cloning.step_consent]] يقرأ صاحب الصوت نفسه جملة الموافقة الظاهرة على الشاشة ويسجّلها، وتُعلَّم خانة الموافقة. ثم [[ui.voice_cloning.submit_button]]. يجهز الصوت عادة في دقيقة تقريبًا، ثم [[ui.voice_cloning.use_in_generator]].
                - لغة الصوت هي لغة الصفحة: الموقع العربي يصنع صوتًا عربيًا، والإنجليزي صوتًا إنجليزيًا.
                - للحصول على أقرب نتيجة: غرفة هادئة دون موسيقى أو أصوات أخرى، وكلام طبيعي، والميكروفون نفسه للجملتين.
                - الصوت المحذوف يبقى محسوبًا من عدد أصوات الباقة 30 يومًا.
                TXT,
                'design:design' => <<<'TXT'
                # تصميم صوت من وصف
                - في الباقات التي تشمله: القائمة [[voice_design.nav]].
                - الخطوات: اكتب الوصف في [[voice_design.prompt_label]] (أو [[voice_design.write_for_me]])، واختر اللغة والجنس، واترك [[voice_design.line_toggle]] أو اكتب الجملة بنفسك، ثم [[voice_design.design_button]]. تُصنع عدة نسخ بالجملة نفسها: اختر المفضلة، ثم [[voice_design.keep]]، وسمّها، و[[voice_design.save]]. يُستخدم بعدها في الاستوديو مثل أي صوت عبر [[voice_design.use_in_studio]].
                - الصوت المصمَّم يبقى باللهجة التي صُمم بها. وفي الباقات ذات العدد المحدد، كل صوت يُحتفظ به يُحسب من عدد الأصوات المصمَّمة في الباقة حتى لو حُذف.
                - التصميم يستهلك رصيدًا (الجملة مرة لكل نسخة). لا تُصمَّم أصوات أطفال ولا تقليد أشخاص حقيقيين.
                - للحساب المجاني محاولة واحدة مجانية: نسخة واحدة تُحسب من أحرفه المجانية. والاحتفاظ بالصوت مع باقة تشمل تصميم الصوت.
                TXT,
                'dubbing:dubbing' => <<<TXT
                # دبلجة الفيديو
                - القائمة [[ui.dub.nav]]. ارفع الفيديو، واختر [[ui.dub.dub_into]] (لهجة عربية أو لكنة إنجليزية) و[[ui.dub.voice_label]]، واترك [[ui.dub.keep_title]] أو أوقفه، ثم اضغط زر الدبلجة. الفيديو الجاهز في [[ui.dub.your_dubs]] ومنه [[ui.dub.download]].
                - في الباقات التي تشمل الدبلجة: كل ثانية فيديو تستهلك {$second} نقطة رصيد، والدبلجة الفاشلة يُعاد رصيدها. للحساب المجاني دبلجة مجانية واحدة لفيديو قصير مع علامة صغيرة، بعد تأكيد البريد.
                - الفيديو يجب أن يكون فيه صوت، ودبلجة واحدة في كل مرة.
                TXT,
                'stt:stt' => <<<'TXT'
                # تحويل الكلام إلى نص
                - القائمة [[transcribe.page.nav]]. أضف التسجيل: [[transcribe.page.upload]] أو [[transcribe.page.link]] أو [[transcribe.page.record]]. اختر [[transcribe.page.language]] أو [[transcribe.page.detect]]، ثم زر التحويل. النص الجاهز في [[transcribe.page.history_title]].
                - النص مقسّم إلى فقرات مع المتحدث، ويمكن تعديله وتسمية المتحدثين ونسخه وترجمته وتنزيله TXT أو SRT أو VTT أو DOCX.
                - يستخدم دقائق التحويل في الباقة، وهي منفصلة عن رصيد الأصوات. الملف يستهلك مدته بالضبط. التعديل والتنزيل والترجمة لا تستهلك دقائق. لمن لا تشمله باقته تجربة مجانية واحدة لتسجيل قصير.
                TXT,
                'agents:agents' => <<<'TXT'
                # الوكلاء لأصحاب الأعمال (مكالمات صوتية ومحادثة كتابية)
                - التبديل بين [[agents.switch_studio]] و[[agents.switch_agents]] من أعلى القائمة.
                - إنشاء وكيل: [[agents.new_agent]]، ثم أربع خطوات:
                  1. [[agents.steps.business]]: [[agents.website_label]] (اختياري، يقرأ منه الخدمات والأسعار والمواعيد)، و[[agents.business_name_label]]، و[[agents.agent_name_label]]، و[[agents.type_label]]، و[[agents.jobs_label]]، و[[agents.language_label]] و[[agents.dialect_label]]، و[[agents.notes_label]] (ما يُكتب هنا يسبق ما في الموقع). ثم [[agents.write_agent]].
                  2. [[agents.steps.voice]]: اختيار الصوت. أي صوت يتكلم اللهجة المختارة.
                  3. [[agents.steps.talk]]: مكالمة تجربة مع الوكيل.
                  4. [[agents.steps.live]]: وضعه في الموقع (إضافة جاهزة أو سطر واحد يُلصق في الموقع) أو مشاركة رابطه أو رمز الاستجابة السريعة.
                - صفحة الوكيل فيها: [[agents.tabs.overview]]، و[[agents.tabs.setup]]، و[[agents.tabs.knowledge]]، و[[agents.tabs.design]]، و[[agents.tabs.live]]، و[[agents.tabs.conversations]]، و[[agents.tabs.customers]].
                - المحادثة أو المكالمات أو الاثنتان: في تبويب [[agents.tabs.setup]]، تحت [[agents.channels.label]]، مفتاحا [[agents.channels.chat]] و[[agents.channels.calls]]. الاثنان مفعّلان في البداية، ويبقى واحد منهما مفعّلًا دائمًا. وتحت كل مفتاح ما يستهلكه الرد أو دقيقة المكالمة.
                - المحادثة في الموقع: لا يُضاف شيء آخر. مع تفعيل [[agents.channels.chat]] يفتح الزر نفسه (الإضافة الجاهزة أو السطر الواحد من تبويب [[agents.tabs.live]]، تحت [[agents.live_add_title]]) على المحادثة، ومع تفعيل [[agents.channels.calls]] أيضًا تبدأ منها المكالمة. ورابط الوكيل ورمز الاستجابة السريعة، تحت [[agents.live_share_title]]، يفتحان المحادثة نفسها. وبعد إضافته يتأكد زر [[agents.install.check]] من ظهوره في الموقع.
                - آخر المحادثات والمكالمات تظهر في [[agents.tabs.conversations]]، والعملاء الذين تركوا بياناتهم في [[agents.tabs.customers]]. وشكل الزر في تبويب [[agents.tabs.design]].
                - المكالمات والردود الكتابية تستهلك رصيد الباقة نفسه، والوكلاء في الباقات التي تشملهم فقط (مذكورة في قسم الباقات).
                - للحساب المجاني مكالمة تجربة مع وكيل جاهز: من [[ui.nav.dashboard]] ثم [[agents.demo.tab]]، يختار نشاطًا ويكلّم وكيله. تُحسب من وقت المكالمات المجاني، بعد تأكيد البريد.
                TXT,
                'billing' => <<<'TXT'
                # الباقات والدفع والاشتراك
                - صفحة الأسعار تعرض كل باقة شهريًا أو سنويًا، وتفاصيلها كاملة في جدول المقارنة. السعر يظهر بعملة البلد.
                - الاشتراك: زر الباقة في صفحة الأسعار، ثم الدفع. طرق الدفع: [[ui.billing.payment_method_stripe]] (ومعها Apple Pay وGoogle Pay حيث يدعمها الجهاز)، وفي مصر [[ui.billing.payment_method_instapay]] و[[ui.billing.payment_method_vodafone_cash]].
                - الدفع اليدوي في مصر: يُرسل المبلغ بالضبط إلى البيانات الظاهرة، ثم [[ui.billing.i_completed_manual_payment]] مع صورة اختيارية للإثبات. يراجعه الفريق ويفعّل الباقة خلال 24 ساعة. الدفع اليدوي لا يتجدد تلقائيًا: يُدفع كل فترة من جديد.
                - إن كانت هناك تجربة مجانية لباقة مدفوعة فهي تظهر في صفحة الأسعار والدفع.
                - الترقية: تبدأ فورًا ويصبح تاريخ الفوترة ذلك اليوم. يُدفع سعر الباقة الجديدة ناقص قيمة الرصيد غير المستخدم، وتبدأ الباقة الجديدة برصيدها كاملًا.
                - النزول لباقة أقل: يبدأ عند التجديد التالي، وتبقى الباقة الحالية حتى ذلك الحين.
                - [[ui.manage_subscription.title]] (من قائمة الاسم): الباقة والحالة وموعد الفوترة القادم، و[[ui.manage_subscription.change_plan]]، و[[ui.manage_subscription.update_saved_card]]، و[[ui.manage_subscription.invoice_history]].
                - الإلغاء: [[ui.manage_subscription.title]] ثم [[ui.manage_subscription.cancel_subscription]]، ثم اختيار السبب و[[ui.manage_subscription.cancel_confirm]]. تبقى الباقة بكل مزاياها حتى نهاية الفترة المدفوعة ولا يُخصم شيء بعدها. قبل ذلك التاريخ يمكن [[ui.manage_subscription.resume_subscription]]. إلا إذا لم تُدفع آخر دفعة تجديد: عندها ينهي الإلغاء الباقة فورًا وينتقل الحساب إلى الباقة المجانية، ولا يُخصم شيء.
                - الشهر: رصيد الباقة يتجدد مع بداية كل شهر فوترة. يُستخدم رصيد الباقة أولًا، ثم أي رصيد هدية.
                TXT,
                'extra:extra' => <<<'TXT'
                # رصيد إضافي
                - في الباقات المدفوعة الشهرية والسنوية، حين يقترب الرصيد من النفاد: [[ui.extra_credits.open]]، ثم عدد الدقائق والدفع مرة واحدة. يُستخدم بعد رصيد الباقة، والمتبقي منه ينتقل مع كل تجديد، وينتهي إذا أُلغيت الباقة مع نهاية فترتها.
                TXT,
                'more' => <<<'TXT'
                # أدوات أخرى
                - إضافة المتصفح: تقرأ أي نص تحدده في أي صفحة ويب بأصوات إسمع، من القائمة التي تظهر بالزر الأيمن. تستخدم رصيد الاستوديو نفسه. صفحة إضافة المتصفح في الأعلى: التثبيت، ثم إنشاء مفتاح شخصي يُلصق في الإضافة.
                - المطورون: صفحة المطورين فيها الشرح وطريقة ربط إسمع بتطبيقات الذكاء الاصطناعي. الواجهة البرمجية في الباقات التي تشملها (مذكورة في تفاصيل كل باقة)، وتستخدم الرصيد نفسه. مفاتيحها تُنشأ في لوحة التحكم من قسم [[developers.dashboard.menu]]، ويظهر لمن تشمل باقته الواجهة البرمجية.
                - تطبيقات الهاتف: تطبيق للآيفون على App Store وتطبيق لأندرويد على Google Play، وروابطهما في أسفل الموقع. داخل التطبيق لا تُباع الباقات: تُشترى من الموقع وتظهر في التطبيق مباشرة.
                TXT,
                'help' => <<<'TXT'
                # المساعدة والسياسات
                - صفحة التواصل: اختيار الموضوع ثم الاسم والبريد والعنوان والرسالة، و[[ui.contact.send_message]]. يرد الفريق بالبريد. فيها أيضًا المحادثة مع الفريق والبريد help@listenai.studio.
                - سياسة الخصوصية وشروط الخدمة وسياسة ملفات الارتباط في أسفل كل صفحة.
                TXT,
            ];
        }

        return [
            'rules' => <<<'TXT'
            # How to use Listen (step by step)
            - This guide is the reference for every question about using the site. Names in quotes are the names of pages and buttons as the English site shows them.
            - Anything that is not in this guide or in the plan details is not made up: say you are not sure, and offer to have the team get back to them.
            - Prices, minutes and limits come only from the plans part of these facts, never from a guess.
            TXT,
            'account' => <<<'TXT'
            # Account: signing up and signing in
            - Free account: at the top, [[ui.nav.get_started]] or [[ui.nav.sign_in]] then create one. Either the quick sign-in buttons at the top of the page, or email: name, email and a password of at least 8 characters, then [[ui.auth.create_account]]. Throwaway email addresses are refused, and an email that already has an account cannot sign up again.
            - A new account starts on the free plan and is signed in at once.
            - Confirming the email: email sign-ups get a message with [[ui.verify_email.mail_button]]. The link works for 3 days. Until it is confirmed, the free characters and free credits do not work. No message? Sign in and press [[ui.verify_email.send_button]] in the notice, and check the spam folder. Accounts made with a quick sign-in button are confirmed already.
            - Signing in: [[ui.nav.sign_in]], then email and password. [[ui.auth.remember_me]] keeps them signed in on that browser.
            - Forgotten or changing the password: on the sign-in page, [[ui.reset_password.forgot_link]], then the email and [[ui.reset_password.send_button]]. The link works once, for 60 minutes. After [[ui.reset_password.reset_button]] the account is signed out on every device, then they sign in with the new password. This is the only way to change a password.
            - There is no account settings page on the website. To change the name or email, write to the team from the contact page, topic [[ui.contact.topic_account]].
            - The name menu at the top of the page has [[ui.nav.dashboard]], billing, [[ui.nav.manage_subscription]], pricing, the browser extension, developers and [[ui.nav.sign_out]].
            - Language: the language menu at the top (English or Arabic). Light or dark: the sun and moon button at the top, saved in that browser.
            - Stopping newsletters: the unsubscribe link at the bottom of any newsletter.
            - Deleting the account: the [[account.delete.title]] page (linked from the privacy policy, and from the contact page when [[ui.contact.topic_delete]] is chosen). Read what is deleted and what is kept, tick the box, then [[account.delete.button]]. It is permanent: voices, texts, cloned and designed voices, agents and all credits. A subscription stops at once, with no refund for the time left. Only payment records are kept, because the law requires them.
            TXT,
            'studio' => <<<TXT
            # The studio: text to speech
            - Where: after signing in, [[ui.nav.dashboard]] then [[ui.dashboard.generate_new_voice]] (on a phone, the [[ui.dashboard.tab_create]] tab). The menu also has [[ui.dashboard.recent_voices]], [[ui.dashboard.command_center]] and [[ui.dashboard.plan_and_defaults]].
            - Steps:
              1. Choose the [[ui.dashboard.voice_language]]: Arabic or English.
              2. Write or paste the text in the box; the name is optional. Under the box are the character counter, the estimated length and the credits it will use.
              3. Choose the speaker in the [[ui.dashboard.library.title]] in the side panel: search, filter by gender and age, a play button to hear each voice, and a heart to keep it in [[ui.dashboard.library.favorites]] (up to 100). Any voice speaks any dialect or accent you choose.
              4. Set the options (below).
              5. Press [[ui.dashboard.generate_voice_now]]. One voice at a time; the button then waits a few seconds.
              6. The voice plays in [[ui.dashboard.output_title]], with the download button.
            - Two kinds of voice: premium and standard. Each plan includes one kind, and its library shows only that kind.
            - With premium voices only: [[ui.dashboard.dialect]] for Arabic ({$startEn}) or the accent for English, [[ui.dashboard.performance_style]], [[ui.dashboard.emotion_tone]], [[ui.dashboard.speed]] (0.5 to 2) and [[ui.dashboard.pitch]] (-10 to 10), and tags inside the text from the [[ui.dashboard.picker.toolbar_reactions]], [[ui.dashboard.picker.toolbar_emotions]] and [[ui.dashboard.picker.toolbar_voice]] menus: a sound such as a laugh plays once where it is written, and a delivery tag such as calm changes the reading from that point. Tags count as characters, and a text made only of tags is refused.
            - [[ui.dashboard.keep_words.title]]: off by default, so a few words may change to sound natural in the dialect. On, the text is read word for word and the dialect changes only the accent. It shows where it applies (for example Arabic with a dialect chosen).
            - [[ui.dashboard.translate_before_speaking]]: on every plan. It translates the text into the voice's language, then speaks it.
            - [[ui.dashboard.dialogue_mode]]: two speakers in one recording, with premium voices, on plans that include it. Each speaker has a name, a voice and a dialect, and every line is read in its speaker's own voice and dialect (a Saudi and an Egyptian speaker in one dialogue, for example).{$ownSpeakers} Each line starts with the speaker's name and a colon. With two different dialects or a voice of the member's own, one recording holds up to {$turns} turns (a change of mood inside a line counts as another turn); split a longer one. [[ui.dashboard.dialogue_example_btn]] writes a sample.
            - [[ui.dashboard.audio_effect]]: places the voice in a room or a device, or polishes it, on plans that include it.
            - An option the plan does not include shows dimmed: on a paid plan with a button naming the plan that has it, on the free plan with one line that leads to the pricing page.
            - Text limit: each plan has a longest text per voice (spaces and tags count). Longer scripts are split across several voices. A long text is made in the background and appears in History when ready; a voice that gets stuck stops without taking credits.
            - Credits: {$second} credits a second of audio, {$minute} a minute, by the real length of the finished audio. A voice that fails is not charged. [[ui.dashboard.credits_left_label]] is beside the Generate button; the details are in [[ui.dashboard.command_center]].
            - When credits run out the studio says so: shorten the text, wait for the plan's new month, or upgrade. Nothing extra is ever charged.
            - Downloading: the download button on the player or in History, then [[ui.scripts.audio_download_as]]. MP3 always; other file types depend on the plan (listed in each plan's details).
            - After three seconds of listening it asks [[ui.rating.question]]: thumbs up or down, with an optional reason for down.
            TXT,
            'pron:pron' => <<<TXT
            # Pronunciation
            - The [[ui.dashboard.pron.button]] button above the text: pick the word from the text (or type it), then mark its letters or write it the way it sounds, then [[ui.dashboard.pron.save]]. Saved words are under [[ui.dashboard.pron.tab_list]] (up to {$words}) and apply to every new voice: in the studio, the browser extension and the developer API. Saving is free, on every plan, and voices already made stay as they are.
            - It is for names, brands and terms. When a member says a word is said wrong, this is the answer; the whole text never needs marking.
            - A saved word is said one way in every text. When it has more than one reading (علم: عِلْم or عَلَم) and the member needs both, they mark it in the text itself at that place: the marks in the text win.
            - When the text has the word with a letter joined to its front (وكريم, لكريم), an option appears as they save so that these are said the same way too.
            - Spoken dialects do not usually say the vowel on a word's last letter, so the letters before it are marked.
            TXT,
            'history' => <<<'TXT'
            # History and sharing
            - [[ui.dashboard.recent_voices]]: every voice, newest first, with a search. The ⋯ menu on each row has [[ui.dashboard.history_use_settings]] (puts the text and settings back in the studio), [[ui.share.menu]] and [[ui.dashboard.delete]]. A failed voice has [[ui.dashboard.history_try_again]]. [[ui.dashboard.show_older_voices]] loads older ones.
            - Deleting cannot be undone and does not return a finished voice's credits.
            - Sharing: [[ui.share.menu]] then [[ui.share.copy_link]]. Whoever opens the link hears the voice but never sees the text or the member's name. [[ui.share.stop]] ends the link. How long a link works is the plan card's [[ui.pricing.lines.label_audio_kept]] line.
            TXT,
            'free' => <<<'TXT'
            # Free characters
            - Every member on the free plan has free characters, given once and not renewed, once the email address or phone number is confirmed. They are used in the studio itself: [[ui.nav.dashboard]] then [[ui.dashboard.generate_new_voice]]. No card is needed.
            - They always use the premium voices, with the studio's options: dialect, style, emotion, tags, dialogue, speed. [[ui.demo_invite.sample_ar]] and [[ui.demo_invite.sample_en]] give a ready script, then [[ui.demo_invite.generate_button]]. The studio shows what is left: [[ui.demo_invite.left]].
            - A voice made with them can be played and shared but not downloaded: downloading comes with any paid plan.
            - They are per person: accounts on the same device share the same characters, and a new account does not bring new ones.
            TXT,
            'cloning:cloning' => <<<'TXT'
            # Voice cloning
            - On plans that include it (listed in each plan's details): the [[ui.nav.voice_cloning]] menu.
            - Steps: [[ui.voice_cloning.step_sample]]: [[ui.voice_cloning.voice_name_label]], then [[ui.voice_cloning.upload_tab]] or [[ui.voice_cloning.record_tab]] a sample of 10 to 30 seconds. Then [[ui.voice_cloning.next_step]]. In [[ui.voice_cloning.step_consent]], the owner of the voice reads the consent sentence shown on screen and records it, and the consent box is ticked. Then [[ui.voice_cloning.submit_button]]. It is usually ready in about a minute; then [[ui.voice_cloning.use_in_generator]].
            - The voice's language is the page's: the Arabic site makes an Arabic voice, the English site an English one.
            - For the closest match: a quiet room with no music or other voices, natural speech, and the same microphone for both recordings.
            - A deleted voice still counts toward the plan's number of voices for 30 days.
            TXT,
            'design:design' => <<<'TXT'
            # Designing a voice from a description
            - On plans that include it: the [[voice_design.nav]] menu.
            - Steps: describe it under [[voice_design.prompt_label]] (or [[voice_design.write_for_me]]), choose the language and gender, leave [[voice_design.line_toggle]] on or write the line yourself, then [[voice_design.design_button]]. Several takes speak the same line: pick the favourite, [[voice_design.keep]], name it and [[voice_design.save]]. It is then used in the studio like any voice, through [[voice_design.use_in_studio]].
            - A designed voice keeps the accent it was designed with. On plans with a set number, every voice kept counts toward the plan's number of designed voices, even once deleted.
            - Designing uses credits (the line once per take). Children's voices and imitations of real people cannot be designed.
            - A free account gets one free try: a single take, which uses its free characters. Keeping the voice comes with a plan that includes Voice Design.
            TXT,
            'dubbing:dubbing' => <<<TXT
            # Video dubbing
            - The [[ui.dub.nav]] menu. Upload the video, choose [[ui.dub.dub_into]] (an Arabic dialect or an English accent) and the [[ui.dub.voice_label]], keep or turn off [[ui.dub.keep_title]], then press the dub button. The finished video is under [[ui.dub.your_dubs]], with [[ui.dub.download]].
            - On plans that include dubbing, each second of video uses {$second} credits, and a failed dub gives its credits back. A free account gets one free dub of a short video with a small mark, after confirming the email.
            - The video must have sound, and one dub runs at a time.
            TXT,
            'stt:stt' => <<<'TXT'
            # Speech to text
            - The [[transcribe.page.nav]] menu. Add the recording: [[transcribe.page.upload]], [[transcribe.page.link]] or [[transcribe.page.record]]. Choose the [[transcribe.page.language]] or [[transcribe.page.detect]], then the convert button. The transcript is under [[transcribe.page.history_title]].
            - It is split into paragraphs with who said each one, and can be edited, speakers named, copied, translated and downloaded as TXT, SRT, VTT or DOCX.
            - It uses the plan's speech-to-text minutes, separate from voice credits. A file uses exactly its length. Editing, downloading and translating use no minutes. A member whose plan does not include it gets one free try for a short recording.
            TXT,
            'agents:agents' => <<<'TXT'
            # Agents for businesses (voice calls and written chat)
            - Switch between [[agents.switch_studio]] and [[agents.switch_agents]] at the top of the menu.
            - Creating an agent: [[agents.new_agent]], then four steps:
              1. [[agents.steps.business]]: [[agents.website_label]] (optional; it reads services, prices and hours from it), [[agents.business_name_label]], [[agents.agent_name_label]], [[agents.type_label]], [[agents.jobs_label]], [[agents.language_label]] and [[agents.dialect_label]], and [[agents.notes_label]] (what is written here wins over the website). Then [[agents.write_agent]].
              2. [[agents.steps.voice]]: choose the voice. Any voice speaks the chosen dialect.
              3. [[agents.steps.talk]]: a test call with the agent.
              4. [[agents.steps.live]]: put it on the website (a ready plugin or one line pasted into the site) or share its link or QR code.
            - The agent's page has [[agents.tabs.overview]], [[agents.tabs.setup]], [[agents.tabs.knowledge]], [[agents.tabs.design]], [[agents.tabs.live]], [[agents.tabs.conversations]] and [[agents.tabs.customers]].
            - Chat, calls or both: on the [[agents.tabs.setup]] tab, under [[agents.channels.label]], switch [[agents.channels.chat]] and [[agents.channels.calls]] on or off. Both are on at first, and one always stays on. Under each switch is what a reply or a call minute uses.
            - The chat on the website: nothing more to add. With [[agents.channels.chat]] on, the same button (the ready plugin or the one line from the [[agents.tabs.live]] tab, under [[agents.live_add_title]]) opens on the chat, and with [[agents.channels.calls]] on too, a call starts from it. The agent's link and QR code, under [[agents.live_share_title]], open the same chat. Once it is added, [[agents.install.check]] confirms the button is on the website.
            - The latest chats and calls show in [[agents.tabs.conversations]], and the customers who left their details in [[agents.tabs.customers]]. The button's look is on the [[agents.tabs.design]] tab.
            - Calls and written replies use the plan's own credits, and agents come only with the plans that include them (listed in the plans part).
            - A free account can try a sample call with a ready agent: [[ui.nav.dashboard]] then [[agents.demo.tab]], choose a business and talk to its agent. It uses the free call time, once the email is confirmed.
            TXT,
            'billing' => <<<'TXT'
            # Plans, paying and the subscription
            - The pricing page shows each plan monthly or yearly, with every detail in the comparison table. Prices show in the country's currency.
            - Subscribing: the plan's button on the pricing page, then pay. Ways to pay: [[ui.billing.payment_method_stripe]] (with Apple Pay and Google Pay where the device supports them), and in Egypt [[ui.billing.payment_method_instapay]] and [[ui.billing.payment_method_vodafone_cash]].
            - Manual payment in Egypt: send the exact amount to the details shown, then [[ui.billing.i_completed_manual_payment]], with an optional proof picture. The team checks it and turns the plan on within 24 hours. A manual payment does not renew by itself: each period is paid again.
            - If a free trial of a paid plan is on offer, it shows on the pricing and payment pages.
            - Moving up: starts right away and the billing date becomes that day. The new plan's price less the value of the unused credits is paid, and the new plan starts with its full credits.
            - Moving down: starts at the next renewal; the current plan stays until then.
            - [[ui.manage_subscription.title]] (from the name menu): the plan, its status and next billing date, [[ui.manage_subscription.change_plan]], [[ui.manage_subscription.update_saved_card]] and [[ui.manage_subscription.invoice_history]].
            - Cancelling: [[ui.manage_subscription.title]], then [[ui.manage_subscription.cancel_subscription]], choose a reason and [[ui.manage_subscription.cancel_confirm]]. The plan keeps all its features until the end of the paid period, and nothing is charged after that. Before that date, [[ui.manage_subscription.resume_subscription]] turns renewal back on. The exception: if the last renewal payment did not go through, cancelling ends the plan straight away and the account moves to the free plan, with nothing more charged.
            - The month: the plan's credits start again with each billing month. The plan's credits are used first, then any gift credits.
            TXT,
            'extra:extra' => <<<'TXT'
            # Extra credits
            - On paid monthly and yearly plans, when credits run low: [[ui.extra_credits.open]], choose the minutes and pay once. They are used after the plan's credits, what is left carries over at each renewal, and they end if the plan is cancelled, at the end of its period.
            TXT,
            'more' => <<<'TXT'
            # Other tools
            - Browser extension: reads any text selected on any web page aloud with Listen voices, from the right-click menu. It uses the same credits as the studio. The browser extension page at the top: install it, then make a personal key and paste it into the extension.
            - Developers: the developers page has the documentation and how to connect Listen to AI apps. The API comes with the plans that include it (listed in each plan's details) and uses the same credits. Its keys are made in the dashboard, in the [[developers.dashboard.menu]] section, shown to members whose plan includes the API.
            - Phone apps: an iPhone app on the App Store and an Android app on Google Play, both linked at the bottom of the site. Plans are not sold inside the apps: they are bought on the website and show in the app straight away.
            TXT,
            'help' => <<<'TXT'
            # Help and policies
            - The contact page: choose the topic, then name, email, subject and message, and [[ui.contact.send_message]]. The team replies by email. It also has a chat with the team, and help@listenai.studio.
            - The privacy policy, terms of service and cookie policy are at the bottom of every page.
            TXT,
        ];
    }
}
