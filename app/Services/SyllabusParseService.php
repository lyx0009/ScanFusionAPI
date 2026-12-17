<?php

namespace App\Services;

class SyllabusParseService
{
    public function __construct(private readonly GroqClient $groq) {}

    /**
     * Extract weekly topics from raw syllabus text using Groq.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function parse(string $syllabusText, ?string $subjectName = null): ?array
    {
        $syllabusText = trim($syllabusText);
        if ($syllabusText === '') {
            return null;
        }

        $syllabusText = mb_substr($syllabusText, 0, 12000);
        $context = $subjectName !== null && $subjectName !== ''
            ? "The syllabus is for the subject \"{$subjectName}\".\n"
            : '';

        $prompt = <<<PROMPT
{$context}You are extracting weekly topics from a course syllabus.
Return ONLY a valid JSON array (no markdown, no explanation) where each item represents one weekly topic.
Each item MUST have these keys:
- "week_number": integer (1-based, sequential)
- "week_label": short label such as "Week 1" or null
- "topic_title": string, concise topic title
- "summary": string, 1-3 sentence summary of the topic
- "objectives": string, learning objectives (newline separated if multiple), or null
- "study_instructions": string, how the student should study the topic, or null
- "key_concepts": string, comma-separated key concepts, or null

If the syllabus mentions literal "Week 1", "Week 2", etc. preserve those numbers. If not, infer sequential weeks from the listed topics/units.
Do not invent topics that are not in the syllabus. Start directly with [ and end with ].

Syllabus text:
{$syllabusText}
PROMPT;

        $raw = $this->groq->chat($prompt, temperature: 0.2, maxTokens: 4000);
        if ($raw === null) {
            return null;
        }

        $decoded = $this->groq->decodeJson($raw);
        if ($decoded === null) {
            return null;
        }

        return $this->normalize($decoded);
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalize(array $items): array
    {
        $topics = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $title = trim((string) ($item['topic_title'] ?? $item['topic'] ?? $item['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $weekNumber = (int) ($item['week_number'] ?? 0);
            if ($weekNumber < 1) {
                $weekNumber = count($topics) + 1;
            }

            $topics[] = [
                'week_number' => $weekNumber,
                'week_label' => isset($item['week_label']) && is_string($item['week_label'])
                    ? trim($item['week_label'])
                    : 'Week '.$weekNumber,
                'topic_title' => mb_substr($title, 0, 200),
                'summary' => $this->nullableString($item['summary'] ?? null),
                'objectives' => $this->nullableString($item['objectives'] ?? null),
                'study_instructions' => $this->nullableString($item['study_instructions'] ?? null),
                'key_concepts' => $this->nullableString($item['key_concepts'] ?? null),
            ];
        }

        usort($topics, fn (array $a, array $b): int => $a['week_number'] <=> $b['week_number']);

        return $topics;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
