<?php

namespace App\Services\Research;

/**
 * Analyzes task complexity to determine optimal model selection.
 *
 * Model tiers based on complexity:
 * - Simple: Quick chat, basic Q&A, simple classification → fast/light models
 * - Medium: Research, analysis, moderate reasoning → balanced models  
 * - Complex: Multi-step, detailed analysis, long context → powerful models
 *
 * This optimizer reduces token usage by matching model size to task needs.
 */
class TaskComplexityAnalyzer
{
    // Complexity thresholds (in tokens/characters for estimation)
    public const COMPLEXITY_SIMPLE = 500;    // < 500 chars = simple
    public const COMPLEXITY_MEDIUM = 2000;   // < 2000 chars = medium
    public const COMPLEXITY_COMPLEX = 10000; // >= 2000 chars = complex

    // Complexity indicators
    private const INDICATORS = [
        'research' => ['research', 'analyze', 'analysis', 'investigate', 'examine', 'study', 'review'],
        'coding' => ['code', 'program', 'function', 'syntax', 'debug', 'script', 'algorithm'],
        'reasoning' => ['compare', 'contrast', 'evaluate', 'explain', 'why', 'how', 'reason', 'logic'],
        'summarization' => ['summarize', 'summary', 'brief', 'condense', 'overview', 'recap'],
        'complexity' => ['complex', 'detailed', 'multi', 'step', 'comprehensive', 'thorough'],
    ];

    /**
     * Analyze a query/prompt to determine its complexity level.
     */
    public function analyzeComplexity(string $query, string $context = ''): string
    {
        $combined = strtolower($query . ' ' . $context);
        $length = strlen($combined);

        // Calculate complexity score based on length and indicators
        $score = $this->calculateScore($combined, $length);

        if ($score <= 3) {
            return 'simple';
        }

        if ($score <= 6) {
            return 'medium';
        }

        return 'complex';
    }

    /**
     * Get recommended model based on complexity and provider.
     */
    public function getModelForComplexity(
        string $complexity,
        string $provider = 'nvidia',
        ?string $visionModel = null,
    ): string {
        $models = $this->getModelRecommendations($provider, $visionModel);

        return $models[$complexity] ?? $models['medium'];
    }

    /**
     * Get timeout recommendation based on complexity.
     */
    public function getTimeoutForComplexity(string $complexity): int
    {
        return match ($complexity) {
            'simple' => 15,
            'medium' => 30,
            'complex' => 60,
            default => 30,
        };
    }

    /**
     * Calculate complexity score from query content.
     */
    private function calculateScore(string $text, int $length): int
    {
        $score = 0;

        // Length-based scoring
        if ($length > self::COMPLEXITY_COMPLEX) {
            $score += 3;
        } elseif ($length > self::COMPLEXITY_MEDIUM) {
            $score += 2;
        } elseif ($length > self::COMPLEXITY_SIMPLE) {
            $score += 1;
        }

        // Keyword-based scoring
        foreach (self::INDICATORS as $indicatorType => $keywords) {
            $matches = 0;
            foreach ($keywords as $keyword) {
                $matches += substr_count($text, $keyword);
            }
            if ($matches >= 2) {
                $score += 2;
            } elseif ($matches === 1) {
                $score += 1;
            }
        }

        return $score;
    }

    /**
     * Get model recommendations by complexity tier.
     */
    private function getModelRecommendations(string $provider, ?string $visionModel = null): array
    {
        if ($provider === 'freellmapi') {
            return [
                'simple' => 'llama-3.1-nemotron-mini-8b-code-aide',  // Fast for simple tasks
                'medium' => 'auto',                                   // Gateway picks best balance
                'complex' => 'poolside/laguna-xs-2.1',                 // Powerful ensemble
            ];
        }

        // NVIDIA NIM models
        return [
            'simple' => 'nvidia/nemotron-3-mini-8b-code-aide',
            'medium' => 'nvidia/nemotron-3-hf-8b',
            'complex' => 'nvidia/nemotron-3-ultra-550b-a55b',
        ];
    }
}