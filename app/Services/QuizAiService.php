<?php

namespace App\Services;

class QuizAiService
{
    private const TYPE_INSTRUCTIONS = [
        'mcq' => 'Multiple choice with 4 options (choice_a, choice_b, choice_c, choice_d). correct_answer must be exactly "a", "b", "c", or "d".',
        'truefalse' => 'True or False questions. choice_a = "True", choice_b = "False", choice_c and choice_d = "". correct_answer must be exactly "a" for True or "b" for False.',
        'identification' => 'Fill-in-the-blank or identification questions. Leave choice_a, choice_b, choice_c, choice_d as empty strings "". correct_answer is the exact word or short phrase.',
    ];

    private const DIFFICULTY_INSTRUCTIONS = [
        'easy' => 'Basic recall and definition questions. Simple and straightforward.',
        'medium' => 'Application and understanding questions. Requires some analysis.',
        'hard' => 'Analysis, evaluation and synthesis questions. Requires deep understanding.',
    ];

    public function __construct(private readonly GroqClient $groq) {}

    /**
     * @return array<int, array<string, string>>|null
     */
    public function generate(
        string $materialText,
        string $topicTitle,
        string $type,
        string $difficulty,
        int $count,
    ): ?array {
        $typeInstruction = self::TYPE_INSTRUCTIONS[$type] ?? self::TYPE_INSTRUCTIONS['mcq'];
        $difficultyInstruction = self::DIFFICULTY_INSTRUCTIONS[$difficulty] ?? self::DIFFICULTY_INSTRUCTIONS['medium'];

        $prompt = <<<PROMPT
Generate exactly {$count} {$type} quiz questions about "{$topicTitle}".
RULES:
- {$typeInstruction}
- {$difficultyInstruction}
- Return ONLY valid JSON array, no markdown, no explanation, no thinking process
- Start directly with [ and end with ]
Required JSON format:
[{"question":"...","choice_a":"...","choice_b":"...","choice_c":"...","choice_d":"...","correct_answer":"a","explanation":"..."}]
Source material:
{$materialText}
PROMPT;

        $response = $this->groq->chat($prompt, temperature: 0.3, maxTokens: 2000);
        if ($response === null) {
            return null;
        }

        return $this->parseQuestions($response);
    }

    /**
     * @return array<int, array<string, string>>|null
     */
    private function parseQuestions(string $content): ?array
    {
        $decoded = $this->groq->decodeJson($content);
        if ($decoded === null) {
            return null;
        }

        if (isset($decoded[0]['question'])) {
            return array_values(array_filter(
                $decoded,
                fn ($question): bool => is_array($question)
                    && is_string($question['question'] ?? null)
                    && trim($question['question']) !== '',
            ));
        }

        return null;
    }
}
