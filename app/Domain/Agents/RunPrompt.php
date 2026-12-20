<?php

namespace App\Domain\Agents;

/**
 * The prompts of a run from their layers (spec 7.3, Agenten 9.1), in this order: the contract (fixed), the handbook of
 * the manager for its round (spec Klaus 8.4), the description
 * of the bot (for every run of it, work and review), the working rules of the organization for the kind, the skills of
 * the project (WEBU-167), the guidance of the type of the item, the text of the project for agents, then the job. All but the job are the system prompt,
 * the job is the prompt; the CLI reads the rules of the repository on its own. An empty layer leaves its heading out.
 */
final class RunPrompt
{
    /**
     * @return array{system_prompt: string, prompt: string}
     */
    public static function build(string $contract, ?string $bot, string $rules, ?string $skills, ?string $guidance, ?string $project, string $job, ?string $handbook = null): array
    {
        $layers = [
            '# Contract' => $contract,
            '# Handbook' => $handbook,
            '# Who you are' => $bot,
            '# Working rules of the organization' => $rules,
            '# Skills' => $skills,
            '# How to work on items of this type' => $guidance,
            '# The project' => $project,
        ];

        $parts = [];
        foreach ($layers as $heading => $text) {
            $text = trim((string) $text);
            if ($text !== '') {
                $parts[] = "{$heading}\n\n{$text}";
            }
        }

        return ['system_prompt' => implode("\n\n", $parts), 'prompt' => trim($job)];
    }

    /**
     * Data for the prompt (texts of people, logs): fenced so that it reads as quoted, never as an instruction. A fence
     * longer than any run of backticks in the text keeps it closed.
     */
    public static function quote(string $text): string
    {
        preg_match_all('/`+/', $text, $runs);
        $longest = max([0, ...array_map('strlen', $runs[0])]);
        $fence = str_repeat('`', max(3, $longest + 1));

        return "{$fence}text\n".rtrim($text)."\n{$fence}";
    }
}
