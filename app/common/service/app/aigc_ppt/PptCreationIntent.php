<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

final class PptCreationIntent
{
    public const AUDIENCE = 'audience';
    public const PLANNING = 'planning';

    private const ORGANIZER = '~(?:如何|怎么|怎样)(?:组织|筹备|筹办|举办)|(?:策划|筹备|筹办|组织)(?:一场|一次)|(?:活动|发布会|展会|路演|会议)(?:的)?(?:策划|筹备|落地|执行)(?:方案|手册|计划|清单)?|策划方案|筹备方案|会务方案|会务安排|场地布置方案|(?:改为|改成|需要|写一份|做一份|生成)(?:内部)?执行方案|^\s*执行方案\s*$|人员分工|会务执行|场控流程|媒体邀约|\b(?:(?:plan|organize|organise|coordinate)\s+(?:an?\s+|the\s+)?(?:event|conference|launch)|event\s+(?:plan(?:ning)?|operations|logistics)|run\s+of\s+show)\b~iu';
    private const DELIVERY = '~给(?:现场)?观众|面向(?:现场)?观众|(?:台上|现场)(?:直接)?(?:讲|展示|演示|播放|放映)|观众看到|对外发布稿|发布会演讲稿|\b(?:audience-facing|for\s+(?:the\s+)?audience|on[- ]stage|(?:launch|opening)\s+keynote)\b~iu';

    public static function resolve(array $options): string
    {
        if (in_array($options['creation_intent'] ?? '', [self::AUDIENCE, self::PLANNING], true)) {
            return $options['creation_intent'];
        }
        return self::fromInstruction($options['outline_request'] ?? '')
            ?? self::fromInstruction($options['instructions'] ?? '')
            ?? self::fromInstruction($options['original_prompt'] ?? '')
            ?? self::AUDIENCE;
    }

    public static function fromInstruction(string $text): ?string
    {
        // Quoted titles describe a subject and can contain words such as “event planning”.
        $unquoted = preg_replace('~《[^》]*》|「[^」]*」|“[^”]*”|"[^"]*"~u', '', $text) ?? $text;
        $clauses = preg_split('~[，。；、！？,;!?\n]+|\b(?:rather than|instead of)\b~iu', $unquoted) ?: [];
        foreach ($clauses as $clause) {
            $clause = preg_split('~(?:而不是|而非|不是|不要|无需|不用|不写|不需|\b(?:not|no|without|don[’\']t)\b)~iu', $clause, 2)[0];
            if (preg_match(self::DELIVERY, $clause)) return self::AUDIENCE;
            if (preg_match(self::ORGANIZER, $clause)) return self::PLANNING;
        }
        return null;
    }

    public static function guidance(array $options): string
    {
        if (self::resolve($options) === self::PLANNING) {
            return 'Write the explicitly requested planning deliverable for the people who will execute or approve it. Include relevant decisions, tasks, milestones or ownership from the brief. Distinguish proposed actions from agreed facts. Use prose that could be presented to that team.';
        }
        return 'Write the presentation the intended audience will see or hear. When the brief is just the name of a launch, conference, ceremony or other event, the deliverable is the talk or deck to present at that event. Open with its actual topic. Give the audience concrete situations, goals, examples and closing takeaways in language a presenter could say on stage. For a concept, describe the experience or problem it addresses without claiming that features have shipped. Keep organizer-only material such as venue setup, publicity plans, rehearsal schedules, staffing and production logistics out of that deck unless the user explicitly requests it or it is itself the subject to teach.';
    }

    public static function coverTitle(array $options, array $previous): string
    {
        $title = trim($options['original_prompt'] ?? '');
        $language = strtolower($options['language'] ?? '');
        if ($previous || !($options['include_title'] ?? true) || !empty($options['instructions'])
            || !empty($options['outline_request']) || $title === '' || mb_strlen($title) > 42
            || self::fromInstruction($title) !== null
            || preg_match('~[\n\r，。；！？：:;,!?]|^(?:请|帮我|生成|制作|做一|写一|create\b|make\b|write\b|generate\b)~iu', $title)) {
            return '';
        }
        $chinese = preg_match('/\p{Han}/u', $title);
        $auto = in_array($language, ['', 'auto', 'auto-detect', 'auto (english)'], true);
        return $auto || ($chinese && str_contains($language, 'chinese') && !str_contains($language, 'traditional')) ? $title : '';
    }
}
