<?php

namespace Sixtec\Monitor\Tests\Feature;

use Sixtec\Monitor\Console\InstallSkills;
use Sixtec\Monitor\Tests\TestCase;

class SkillsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/sixtec-monitor-skills-'.uniqid();
        mkdir($this->directory, 0777, true);
        $this->app->setBasePath($this->directory);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    public function test_the_skill_has_the_frontmatter_the_tools_read(): void
    {
        $skill = (string) file_get_contents(InstallSkills::source().'/SKILL.md');

        $this->assertMatchesRegularExpression('/\A---\nname: sixtec-monitor\ndescription: .{50,1024}\n---\n/', $skill);
        $this->assertFileExists(dirname(InstallSkills::source(), 3).'/boost/guidelines/core.blade.php');
    }

    public function test_installs_for_claude_code(): void
    {
        $this->artisan('sixtec:monitor:skills --claude')
            ->expectsOutputToContain('Claude Code: .claude/skills/sixtec-monitor/SKILL.md')
            ->assertSuccessful();

        $this->assertFileEquals(InstallSkills::source().'/SKILL.md', $this->directory.'/.claude/skills/sixtec-monitor/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->directory.'/.agents');
    }

    public function test_codex_and_antigravity_share_one_copy(): void
    {
        $this->artisan('sixtec:monitor:skills --codex --antigravity')
            ->expectsOutputToContain('Codex and Antigravity: .agents/skills/sixtec-monitor/SKILL.md')
            ->assertSuccessful();

        $this->assertFileEquals(InstallSkills::source().'/SKILL.md', $this->directory.'/.agents/skills/sixtec-monitor/SKILL.md');
        $this->assertDirectoryDoesNotExist($this->directory.'/.claude');
    }

    public function test_all_installs_both_folders(): void
    {
        $this->artisan('sixtec:monitor:skills --all')->assertSuccessful();

        $this->assertFileExists($this->directory.'/.claude/skills/sixtec-monitor/SKILL.md');
        $this->assertFileExists($this->directory.'/.agents/skills/sixtec-monitor/SKILL.md');
    }

    public function test_without_options_uses_the_tools_the_project_has(): void
    {
        touch($this->directory.'/AGENTS.md');

        $this->artisan('sixtec:monitor:skills --no-interaction')
            ->expectsOutputToContain('Codex: .agents/skills/sixtec-monitor/SKILL.md')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($this->directory.'/.claude');
    }

    public function test_without_options_or_tools_asks_in_a_terminal(): void
    {
        $this->artisan('sixtec:monitor:skills')
            ->expectsChoice('Which AI coding tools does this project use? (comma-separated)', ['Claude Code'], ['Claude Code', 'Codex', 'Antigravity'])
            ->assertSuccessful();

        $this->assertFileExists($this->directory.'/.claude/skills/sixtec-monitor/SKILL.md');
    }

    public function test_without_options_or_tools_fails_in_a_pipeline(): void
    {
        $this->artisan('sixtec:monitor:skills --no-interaction')
            ->expectsOutputToContain('Choose a tool')
            ->assertFailed();
    }

    public function test_an_edited_copy_is_kept_unless_forced(): void
    {
        $file = $this->directory.'/.claude/skills/sixtec-monitor/SKILL.md';
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, 'edited by the team');

        $this->artisan('sixtec:monitor:skills --claude --no-interaction')
            ->expectsOutputToContain('run with --force')
            ->assertSuccessful();
        $this->assertSame('edited by the team', file_get_contents($file));

        $this->artisan('sixtec:monitor:skills --claude --force')->assertSuccessful();
        $this->assertFileEquals(InstallSkills::source().'/SKILL.md', $file);
    }

    public function test_an_unchanged_copy_is_updated_without_asking(): void
    {
        $this->artisan('sixtec:monitor:skills --claude')->assertSuccessful();
        file_put_contents($this->directory.'/.claude/skills/sixtec-monitor/old-file.md', 'x');

        // A leftover file makes the copy "changed": --force replaces the whole folder.
        $this->artisan('sixtec:monitor:skills --claude --force')->assertSuccessful();
        $this->assertFileDoesNotExist($this->directory.'/.claude/skills/sixtec-monitor/old-file.md');

        $this->artisan('sixtec:monitor:skills --claude --no-interaction')
            ->doesntExpectOutputToContain('run with --force')
            ->assertSuccessful();
    }
}
