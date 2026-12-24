<?php

declare(strict_types=1);

namespace Tests;

use Composer\Composer;
use Composer\Factory;
use Composer\Installer;
use Composer\IO\BufferIO;
use Composer\Util\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Saucebase\ModuleInstaller\Exceptions\ModuleInstallerException;
use Saucebase\ModuleInstaller\Plugin;

/** Runs Composer's real solver, offline, and reads the lock file it writes. */
final class SkipUpdatesTest extends TestCase
{
    private string $app;

    private string $cwd;

    private string $output = '';

    private BufferIO $io;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->app = sys_get_temp_dir().'/skip-updates-'.uniqid('', true);
        mkdir($this->app);
        chdir($this->app);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        (new Filesystem)->removeDirectory($this->app);
    }

    public function test_a_listed_module_stays_at_its_locked_version_while_others_update(): void
    {
        $old = [$this->module('acme/blog', '1.0.0'), $this->module('acme/shop', '1.0.0')];
        $new = [...$old, $this->module('acme/blog', '1.1.0'), $this->module('acme/shop', '1.1.0')];
        $require = ['acme/blog' => '^1.0', 'acme/shop' => '^1.0'];

        $this->update($old, $require);
        $this->assertSame(0, $this->update($new, $require, skip: ['blog']), $this->output);

        $this->assertSame(['acme/blog' => '1.0.0', 'acme/shop' => '1.1.0'], $this->locked());
        $this->assertStringContainsString('acme/blog stays at 1.0.0', $this->output);
        $this->assertStringContainsString('1.1.0 is available', $this->output);
        $this->assertStringContainsString('saucebase.json', $this->output);
    }

    public function test_naming_a_listed_module_does_not_update_it(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0']);
        $this->update($this->blogVersions(), ['acme/blog' => '^1.0'], skip: ['blog'], only: ['acme/blog']);

        $this->assertSame(['acme/blog' => '1.0.0'], $this->locked());
    }

    public function test_a_module_updates_again_once_it_is_off_the_list(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0']);
        $this->update($this->blogVersions(), ['acme/blog' => '^1.0'], skip: ['blog']);
        $this->update($this->blogVersions(), ['acme/blog' => '^1.0']);

        $this->assertSame(['acme/blog' => '1.1.0'], $this->locked());
    }

    public function test_nothing_is_said_about_a_listed_module_with_no_newer_version(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0']);
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertStringNotContainsString('acme/blog', $this->output);
    }

    public function test_a_module_that_needs_a_newer_version_of_a_listed_one_stops_the_update(): void
    {
        $blog = $this->module('acme/blog', '1.0.0');
        $this->update([$blog, $this->module('acme/shop', '1.0.0')], ['acme/blog' => '^1.0', 'acme/shop' => '^1.0']);

        $result = $this->update(
            [...$this->blogVersions(), $this->module('acme/shop', '2.0.0', ['acme/blog' => '^1.1'])],
            ['acme/blog' => '^1.0', 'acme/shop' => '^2.0'],
            skip: ['blog'],
        );

        $this->assertNotSame(0, $result);
        $this->assertStringContainsString('acme/blog stays at 1.0.0', $this->output);
        $this->assertSame(['acme/blog' => '1.0.0', 'acme/shop' => '1.0.0'], $this->locked());
    }

    public function test_a_listed_module_on_a_branch_stays_at_its_commit(): void
    {
        $this->update([$this->module('acme/blog', 'dev-main', reference: 'aaa')], ['acme/blog' => 'dev-main']);
        $result = $this->update([$this->module('acme/blog', 'dev-main', reference: 'bbb')], ['acme/blog' => 'dev-main'], skip: ['blog']);

        $this->assertSame(0, $result, $this->output);
        $this->assertSame('aaa', $this->lock()['packages'][0]['dist']['reference']);
    }

    /** Locked as the local copy, a module has no original to merge from: its next update would replace the app's changes. */
    public function test_a_listed_module_stays_locked_to_its_download_when_the_app_offers_its_own_copy(): void
    {
        $release = $this->module('acme/blog', '1.0.0');
        $this->update([$release], ['acme/blog' => '^1.0']);

        $ownCopy = ['dist' => ['type' => 'path', 'url' => 'modules/blog', 'reference' => 'ccc']] + $release;
        $this->update([$ownCopy, $release], ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertSame('zip', $this->lock()['packages'][0]['dist']['type']);
    }

    public function test_a_listed_module_whose_version_was_withdrawn_stays_locked(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0']);
        $result = $this->update([$this->module('acme/blog', '1.1.0')], ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertSame(0, $result, $this->output);
        $this->assertSame(['acme/blog' => '1.0.0'], $this->locked());
    }

    public function test_a_listed_release_whose_tag_was_moved_stays_at_its_commit(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0', reference: 'aaa')], ['acme/blog' => '^1.0']);
        $result = $this->update([$this->module('acme/blog', '1.0.0', reference: 'bbb')], ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertSame(0, $result, $this->output);
        $this->assertSame('aaa', $this->lock()['packages'][0]['dist']['reference']);
    }

    /** Modules of one name share a folder, whatever their vendor. */
    public function test_every_module_in_a_listed_folder_stays(): void
    {
        $require = ['acme/blog' => '^1.0', 'other/blog' => '^1.0'];
        $old = [$this->module('acme/blog', '1.0.0'), $this->module('other/blog', '1.0.0')];
        $this->update($old, $require);
        $this->update([...$old, $this->module('acme/blog', '1.1.0'), $this->module('other/blog', '1.1.0')], $require, skip: ['blog']);

        $this->assertSame(['acme/blog' => '1.0.0', 'other/blog' => '1.0.0'], $this->locked());
    }

    public function test_what_a_listed_module_requires_still_updates_within_its_range(): void
    {
        $blog = $this->module('acme/blog', '1.0.0', ['acme/library' => '^1.0']);
        $library = $this->module('acme/library', '1.0.0', type: 'library');
        $this->update([$blog, $library], ['acme/blog' => '^1.0']);
        $this->update([$blog, $library, $this->module('acme/library', '1.1.0', type: 'library')], ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertSame(['acme/blog' => '1.0.0', 'acme/library' => '1.1.0'], $this->locked());
    }

    public function test_a_withdrawn_version_keeps_what_only_it_requires(): void
    {
        $libraries = [
            $this->module('acme/old', '1.0.0', ['acme/older' => '^1.0'], type: 'library'),
            $this->module('acme/older', '1.0.0', type: 'library'),
        ];
        $this->update([$this->module('acme/blog', '1.0.0', ['acme/old' => '^1.0']), ...$libraries], ['acme/blog' => '^1.0']);
        $result = $this->update([$this->module('acme/blog', '1.1.0'), ...$libraries], ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertSame(0, $result, $this->output);
        $this->assertSame(['acme/blog' => '1.0.0', 'acme/old' => '1.0.0', 'acme/older' => '1.0.0'], $this->locked());
    }

    public function test_a_listed_module_on_a_branch_with_no_download_stays_at_its_commit(): void
    {
        $at = fn (string $commit): array => ['source' => ['type' => 'git', 'url' => 'https://example.test/blog.git', 'reference' => $commit]]
            + array_diff_key($this->module('acme/blog', 'dev-main'), ['dist' => true]);

        $this->update([$at('aaa')], ['acme/blog' => 'dev-main']);
        $result = $this->update([$at('bbb')], ['acme/blog' => 'dev-main'], skip: ['blog']);

        $this->assertSame(0, $result, $this->output);
        $this->assertSame('aaa', $this->lock()['packages'][0]['source']['reference']);
    }

    public function test_a_listed_module_that_is_not_locked_yet_installs_at_its_newest_version(): void
    {
        $this->update($this->blogVersions(), ['acme/blog' => '^1.0'], skip: ['blog']);

        $this->assertSame(['acme/blog' => '1.1.0'], $this->locked());
    }

    public function test_a_saucebase_json_that_cannot_be_read_stops_the_update(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0']);

        try {
            $this->update($this->blogVersions(), ['acme/blog' => '^1.0'], saucebaseJson: '{"skip-updates": ["blog"],}');
            $this->fail('The update ran without knowing which modules to skip.');
        } catch (ModuleInstallerException $e) {
            $this->assertStringContainsString('saucebase.json is not valid JSON', $e->getMessage());
        }

        $this->assertSame(['acme/blog' => '1.0.0'], $this->locked());
    }

    public function test_an_install_neither_reads_nor_reports_the_list(): void
    {
        $this->update([$this->module('acme/blog', '1.0.0')], ['acme/blog' => '^1.0']);
        file_put_contents('saucebase.json', '{"skip-updates": ["not-here"],}');

        $this->assertSame(0, $this->composer()->setDryRun(true)->run(), $this->output);
        $this->assertStringNotContainsString('skip-updates', $this->io->getOutput());
    }

    /** @param list<string> $skip */
    #[DataProvider('namesThatHoldNothing')]
    public function test_a_name_that_is_not_an_installed_module_is_reported(array $skip, string $reported): void
    {
        $library = $this->module('acme/library', '1.0.0', type: 'library');
        $require = ['acme/blog' => '^1.0', 'acme/library' => '^1.0'];
        $this->update([$this->module('acme/blog', '1.0.0'), $library], $require);
        $this->update([...$this->blogVersions(), $library], $require, skip: $skip);

        $this->assertSame('1.1.0', $this->locked()['acme/blog']);
        $this->assertStringContainsString("\"$reported\" in skip-updates in saucebase.json is not an installed module", $this->output);
    }

    /** @return array<string, array{list<string>, string}> */
    public static function namesThatHoldNothing(): array
    {
        return [
            'a typo' => [['blgo'], 'blgo'],
            'the package name' => [['acme/blog'], 'acme/blog'],
            'a package that is not a module' => [['library'], 'library'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function blogVersions(): array
    {
        return [$this->module('acme/blog', '1.0.0'), $this->module('acme/blog', '1.1.0')];
    }

    /**
     * @param  array<string, string>  $require
     * @return array<string, mixed>
     */
    private function module(string $name, string $version, array $require = [], string $type = 'saucebase-module', string $reference = 'aaa'): array
    {
        return [
            'name' => $name,
            'version' => $version,
            'type' => $type,
            'require' => (object) $require,
            'dist' => ['type' => 'zip', 'url' => "https://example.test/$name-$version.zip", 'reference' => $reference],
        ];
    }

    /**
     * Runs `composer update --no-install`.
     *
     * @param  list<array<string, mixed>>  $available
     * @param  array<string, string>  $require
     * @param  list<string>  $skip
     * @param  list<string>  $only
     */
    private function update(array $available, array $require, array $skip = [], array $only = [], ?string $saucebaseJson = null): int
    {
        file_put_contents('composer.json', json_encode([
            'name' => 'acme/app',
            'require' => $require,
            'repositories' => [['type' => 'package', 'package' => $available], ['packagist.org' => false]],
        ]));
        file_put_contents('saucebase.json', $saucebaseJson ?? json_encode(['framework' => 'vue', 'skip-updates' => $skip]));

        $installer = $this->composer()->setUpdate(true)->setInstall(false);
        if ($only !== []) {
            $installer->setUpdateAllowList($only);
        }

        $result = $installer->run();
        $this->output = $this->io->getOutput();

        return $result;
    }

    /** Composer in the app, with the plugin on. */
    private function composer(): Installer
    {
        $this->io = new BufferIO;
        $composer = Factory::create($this->io, null, true);
        $this->assertInstanceOf(Composer::class, $composer);

        $plugin = new Plugin;
        $plugin->activate($composer, $this->io);
        $composer->getEventDispatcher()->addSubscriber($plugin);

        return Installer::create($this->io, $composer);
    }

    /** @return array<string, mixed> */
    private function lock(): array
    {
        return json_decode((string) file_get_contents('composer.lock'), true);
    }

    /** @return array<string, string> */
    private function locked(): array
    {
        return array_column($this->lock()['packages'], 'version', 'name');
    }
}
