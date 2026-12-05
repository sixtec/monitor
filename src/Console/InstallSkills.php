<?php

namespace Sixtec\Monitor\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * Copies the `sixtec-monitor` skill into the project, where AI coding tools
 * find it: Claude Code reads `.claude/skills/`, Codex and Antigravity read
 * `.agents/skills/`. All of them use the same SKILL.md format, so one copy
 * per folder is enough.
 *
 * Laravel Boost users get the same skill from `boost:install`/`boost:update`
 * (the package ships it in resources/boost/).
 */
class InstallSkills extends Command
{
    protected $signature = 'sixtec:monitor:skills
                            {--claude : Claude Code (.claude/skills)}
                            {--codex : OpenAI Codex (.agents/skills)}
                            {--antigravity : Google Antigravity (.agents/skills)}
                            {--all : Every supported tool}
                            {--force : Replace a copy that was changed}';

    protected $description = 'Install the Sixtec Monitor skill for AI coding tools (Claude Code, Codex, Antigravity)';

    public const SKILL = 'sixtec-monitor';

    /** Tool => [name, folder that holds skills]. */
    private const TOOLS = [
        'claude' => ['Claude Code', '.claude/skills'],
        'codex' => ['Codex', '.agents/skills'],
        'antigravity' => ['Antigravity', '.agents/skills'],
    ];

    public function handle(Filesystem $files): int
    {
        $tools = $this->tools();

        if ($tools === []) {
            $this->error('Choose a tool: --claude, --codex, --antigravity or --all.');

            return self::FAILURE;
        }

        $source = self::source();

        // Codex and Antigravity share .agents/skills: one copy serves both.
        $folders = [];
        foreach ($tools as $tool) {
            [$name, $folder] = self::TOOLS[$tool];
            $folders[$folder][] = $name;
        }

        foreach ($folders as $folder => $names) {
            $target = base_path($folder.'/'.self::SKILL);
            $relative = $folder.'/'.self::SKILL.'/SKILL.md';
            $label = implode(' and ', $names);

            if ($files->isDirectory($target) && ! $this->sameAs($files, $source, $target) && ! $this->option('force')) {
                if (! $this->input->isInteractive() || ! $this->confirm("{$relative} was changed. Replace it with the package's version?")) {
                    $this->warn("Kept {$relative} ({$label}): run with --force to replace it.");

                    continue;
                }
            }

            $files->deleteDirectory($target);
            $files->copyDirectory($source, $target);
            $this->info("✓ {$label}: {$relative}");
        }

        $this->line('Commit the skill so the whole team gets it. Run this command again after updating the package.');

        return self::SUCCESS;
    }

    /** Where the skill lives in the package (also read by Laravel Boost). */
    public static function source(): string
    {
        return dirname(__DIR__, 2).'/resources/boost/skills/'.self::SKILL;
    }

    /**
     * The tools from the options; without options, the ones the project
     * already uses, or a question in a terminal.
     *
     * @return list<string>
     */
    private function tools(): array
    {
        if ($this->option('all')) {
            return array_keys(self::TOOLS);
        }

        $chosen = array_values(array_filter(array_keys(self::TOOLS), fn (string $tool): bool => (bool) $this->option($tool)));

        if ($chosen !== []) {
            return $chosen;
        }

        $detected = $this->detect();

        if ($detected !== []) {
            return $detected;
        }

        if (! $this->input->isInteractive()) {
            return [];
        }

        $names = array_map(fn (array $tool): string => $tool[0], self::TOOLS);
        $answers = (array) $this->choice('Which AI coding tools does this project use? (comma-separated)', array_values($names), 0, null, true);

        return array_values(array_filter(array_keys(self::TOOLS), fn (string $tool): bool => in_array($names[$tool], $answers, true)));
    }

    /**
     * Tools whose files are already in the project.
     *
     * @return list<string>
     */
    private function detect(): array
    {
        $exists = fn (string $path): bool => file_exists(base_path($path));

        return array_values(array_filter([
            $exists('.claude') || $exists('CLAUDE.md') ? 'claude' : null,
            $exists('.codex') || $exists('AGENTS.md') ? 'codex' : null,
            $exists('.agent') || $exists('GEMINI.md') ? 'antigravity' : null,
            // .agents/ alone does not say which tool: Codex and Antigravity read the same copy.
            $exists('.agents') && ! $exists('.codex') && ! $exists('AGENTS.md') && ! $exists('.agent') && ! $exists('GEMINI.md') ? 'codex' : null,
        ]));
    }

    private function sameAs(Filesystem $files, string $source, string $target): bool
    {
        $list = fn (string $directory): array => collect($files->allFiles($directory))
            ->mapWithKeys(fn ($file): array => [$file->getRelativePathname() => md5_file($file->getPathname())])
            ->sortKeys()
            ->all();

        return $list($source) === $list($target);
    }
}
