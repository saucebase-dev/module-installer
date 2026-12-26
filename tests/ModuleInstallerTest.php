<?php

declare(strict_types=1);

namespace Tests;

use Composer\Composer;
use Composer\Installer\BinaryInstaller;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\Package\Package;
use Composer\Package\PackageInterface;
use Composer\Package\RootPackage;
use Composer\Package\Version\VersionParser;
use Composer\PartialComposer;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Repository\RepositoryManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use Saucebase\ModuleInstaller\Exceptions\ModuleInstallerException;
use Saucebase\ModuleInstaller\Installer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Shim that avoids LibraryInstaller's heavy constructor.
 *
 * @property PartialComposer $composer
 * @property IOInterface $io
 */
final class TestableInstaller extends Installer
{
    public function __construct(?IOInterface $io = null, ?Composer $composer = null)
    {
        $this->io = $io;
        $this->composer = $composer;
        // Provide a no-op binaryInstaller since we bypass LibraryInstaller's constructor.
        $this->binaryInstaller = new class extends BinaryInstaller
        {
            public function __construct() {}

            public function removeBinaries(PackageInterface $package): void {}

            public function installBinaries(PackageInterface $package, string $installPath, bool $warnOnOverwrite = true): void {}
        };
    }

    public function callGetModuleName(PackageInterface $package): string
    {
        return parent::getModuleName($package);
    }

    public function callGetBaseInstallationPath(): string
    {
        return parent::getBaseInstallationPath();
    }

    public function callGetUpdateStrategy(): string
    {
        return parent::getUpdateStrategy();
    }

    public function callStashModuleDir(string $path): ?string
    {
        return parent::stashModuleDir($path);
    }

    public function callMergeStash(string $stash, string $base, string $install): void
    {
        parent::mergeStash($stash, $base, $install);
    }

    public function callStageConflictInIndex(
        string $ours,
        string $base,
        string $theirs,
        string $installPath,
        string $relativePathname
    ): void {
        parent::stageConflictInIndex($ours, $base, $theirs, $installPath, $relativePathname);
    }

    public function callRestoreStash(string $stashPath, PackageInterface $package): void
    {
        parent::restoreStash($stashPath, $package);
    }

    public function callIsPathRepository(PackageInterface $package): bool
    {
        return parent::isPathRepository($package);
    }

    public function callIsInstalledModuleResolvedAsPath(PackageInterface $package): bool
    {
        return parent::isInstalledModuleResolvedAsPath($package);
    }

    public function callResolveRegistrationTarget(PackageInterface $initial, PackageInterface $target): PackageInterface
    {
        return parent::resolveRegistrationTarget($initial, $target);
    }

    // ---- Framework-aware file copying ----

    private string $saucebaseJsonPath = '';

    public function setSaucebaseJsonPath(string $path): void
    {
        $this->saucebaseJsonPath = $path;
    }

    protected function getSaucebaseJsonPath(): string
    {
        return $this->saucebaseJsonPath !== '' ? $this->saucebaseJsonPath : parent::getSaucebaseJsonPath();
    }

    public function callGetSelectedFramework(): ?string
    {
        return parent::getSelectedFramework();
    }

    public function callCopyFrameworkFiles(PackageInterface $package): void
    {
        parent::copyFrameworkFiles($package);
    }

    public function callFlattenFrameworkFiles(string $jsRoot, string $framework): void
    {
        parent::flattenFrameworkFiles($jsRoot, $framework);
    }

    public ?bool $forcePathRepository = null;

    protected function isPathRepository(PackageInterface $package): bool
    {
        if ($this->forcePathRepository !== null) {
            return $this->forcePathRepository;
        }

        return parent::isPathRepository($package);
    }

    public function callShouldDeleteOnRemove(): bool
    {
        return parent::shouldDeleteOnRemove();
    }

    public bool $copyFrameworkFilesInvoked = false;

    protected function copyFrameworkFiles(PackageInterface $package): void
    {
        $this->copyFrameworkFilesInvoked = true;
        parent::copyFrameworkFiles($package);
    }

    public bool $parentInstallInvoked = false;

    /** Stands in for what Composer puts on disk, e.g. a symlink from a path repository. */
    public ?\Closure $onParentInstall = null;

    protected function parentInstall(InstalledRepositoryInterface $repo, PackageInterface $package): PromiseInterface
    {
        $this->parentInstallInvoked = true;
        if ($this->onParentInstall) {
            ($this->onParentInstall)($package);
        }

        return \React\Promise\resolve(null);
    }

    public function callRemoveExcludedDirectories(PackageInterface $package): void
    {
        parent::removeExcludedDirectories($package);
    }

    public string $backupRoot = '';

    protected function getBackupRoot(): string
    {
        // Never the real working directory: tests would leave archives in the repo.
        return $this->backupRoot !== '' ? $this->backupRoot : sys_get_temp_dir().'/module-backups-test';
    }

    public bool $downloadBaseInvoked = false;

    public ?PackageInterface $base = null;

    /** Stands in for what the downloads put on disk; each gets the folder. */
    public ?\Closure $onDownloadBase = null;

    public ?\Closure $onDownloadFresh = null;

    protected function downloadBase(PackageInterface $initial, string $basePath): PromiseInterface
    {
        $this->downloadBaseInvoked = true;
        $this->base = $initial;
        mkdir($basePath, 0755, true);
        if ($this->onDownloadBase) {
            ($this->onDownloadBase)($basePath);
        }

        return \React\Promise\resolve(null);
    }

    protected function downloadFresh(PackageInterface $package, string $path): PromiseInterface
    {
        if ($this->onDownloadFresh) {
            ($this->onDownloadFresh)($path);
        }

        return \React\Promise\resolve(null);
    }
}

final class ModuleInstallerTest extends TestCase
{
    public function test_supports_default_module_type(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        $installer = new TestableInstaller($io, $composer);

        // Saucebase's own modules and the ones an application writes, so neither needs setup.
        $this->assertTrue($installer->supports('saucebase-module'));
        $this->assertTrue($installer->supports('laravel-module'));
        $this->assertTrue($installer->supports('saucebase-template'));
        $this->assertFalse($installer->supports('library'));
        $this->assertFalse($installer->supports('composer-plugin'));
    }

    public function test_supports_custom_module_type_from_extra(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-type' => 'saucebase-module']);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);

        $this->assertTrue($installer->supports('saucebase-module'));
        $this->assertFalse($installer->supports('laravel-module'));
    }

    public function test_get_install_path_uses_default_modules_dir_when_no_composer(): void
    {
        // Composer is null -> should fall back to DEFAULT_ROOT ("modules")
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $pkg = new Package('saucebase/something-nice', '1.0.0.0', '1.0.0');

        $this->assertSame('modules/something-nice', $installer->getInstallPath($pkg));
    }

    public function test_get_install_path_uses_default_when_no_module_dir_in_extra(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        // Root package present, but without extra['module-dir']
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra([]); // nothing set
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);
        $pkg = new Package('vendor/awesome-toolkit', '1.0.0.0', '1.0.0');

        $this->assertSame('modules/awesome-toolkit', $installer->getInstallPath($pkg));
    }

    public function test_get_install_path_honors_extra_module_dir(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => 'CustomModules']); // custom dir
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);
        $pkg = new Package('vendor/awesome-toolkit', '1.0.0.0', '1.0.0');

        $this->assertSame('CustomModules/awesome-toolkit', $installer->getInstallPath($pkg));
    }

    public function test_get_module_name_returns_lowercase_slug(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $cases = [
            'saucebase/auth' => 'auth',
            'saucebase/billing' => 'billing',
            'saucebase/my-module' => 'my-module',
            'saucebase/some-CAPS' => 'some-caps',
            'vendor/awesome-toolkit' => 'awesome-toolkit',
        ];

        foreach ($cases as $packageName => $expected) {
            $pkg = $this->createStub(PackageInterface::class);
            $pkg->method('getPrettyName')->willReturn($packageName);
            $this->assertSame($expected, $installer->callGetModuleName($pkg), "Failed for: $packageName");
        }
    }

    public function test_get_module_name_throws_on_invalid_pretty_name(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);
        $installer = new TestableInstaller($io, $composer);

        $bad = $this->createStub(PackageInterface::class);
        $bad->method('getPrettyName')->willReturn('invalidname'); // no slash

        $this->expectException(ModuleInstallerException::class);
        $installer->callGetModuleName($bad);
    }

    // -------------------------------------------------------------------------
    // getUpdateStrategy
    // -------------------------------------------------------------------------

    public function test_get_update_strategy_returns_merge_by_default(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $this->assertSame('merge', $installer->callGetUpdateStrategy());
    }

    public function test_get_update_strategy_returns_overwrite_when_configured(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-update-strategy' => 'overwrite']);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);

        $this->assertSame('overwrite', $installer->callGetUpdateStrategy());
    }

    public function test_get_update_strategy_falls_back_on_invalid_value_and_warns(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())->method('writeError');

        $composer = $this->createStub(Composer::class);

        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-update-strategy' => 'bogus']);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);

        $this->assertSame('merge', $installer->callGetUpdateStrategy());
    }

    // -------------------------------------------------------------------------
    // stashModuleDir
    // -------------------------------------------------------------------------

    public function test_stash_renames_dir_to_temp_location(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $source = sys_get_temp_dir().'/module-stash-test-src-'.uniqid('', true);
        mkdir($source);
        file_put_contents($source.'/custom.txt', 'hello');

        $stash = $installer->callStashModuleDir($source);

        $this->assertNotNull($stash);
        $this->assertDirectoryDoesNotExist($source);
        $this->assertDirectoryExists($stash);
        $this->assertFileExists($stash.'/custom.txt');

        // Cleanup
        (new Filesystem)->remove($stash);
    }

    public function test_stash_returns_null_when_dir_does_not_exist(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $this->assertNull($installer->callStashModuleDir('/nonexistent/path/'.uniqid('', true)));
    }

    // -------------------------------------------------------------------------
    // mergeStash
    // -------------------------------------------------------------------------

    private function makeTempDir(): string
    {
        $path = sys_get_temp_dir().'/merge-test-'.uniqid('', true);
        mkdir($path, 0755, true);

        return $path;
    }

    public function test_merge_stash_applies_upstream_changes_to_unedited_file(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();

        // base == stash (user made no edits), upstream changed the file
        file_put_contents($stash.'/api.php', "line1\nline2\n");
        file_put_contents($base.'/api.php', "line1\nline2\n");
        file_put_contents($install.'/api.php', "line1\nline2-upstream\n");

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame("line1\nline2-upstream\n", file_get_contents($install.'/api.php'));

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    public function test_merge_stash_preserves_user_edits_when_upstream_unchanged(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();

        // User edited line 2; upstream kept the file as-is
        file_put_contents($stash.'/api.php', "line1\nline2-user\n");
        file_put_contents($base.'/api.php', "line1\nline2\n");
        file_put_contents($install.'/api.php', "line1\nline2\n");

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame("line1\nline2-user\n", file_get_contents($install.'/api.php'));

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    public function test_merge_stash_merges_non_overlapping_edits(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();

        $baseContent = "line1\nline2\nline3\nline4\nline5\n";
        $userContent = "line1-user\nline2\nline3\nline4\nline5\n";   // user changed line 1
        $upstreamContent = "line1\nline2\nline3\nline4\nline5-up\n";  // upstream changed line 5

        file_put_contents($stash.'/api.php', $userContent);
        file_put_contents($base.'/api.php', $baseContent);
        file_put_contents($install.'/api.php', $upstreamContent);

        $installer->callMergeStash($stash, $base, $install);

        $result = file_get_contents($install.'/api.php');
        $this->assertStringContainsString('line1-user', $result);
        $this->assertStringContainsString('line5-up', $result);
        $this->assertStringNotContainsString('<<<<<<<', $result);

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    public function test_merge_stash_inserts_conflict_markers_on_overlapping_edits(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())->method('writeError');

        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();

        // Both sides changed the same line
        file_put_contents($stash.'/api.php', "original\n");
        file_put_contents($base.'/api.php', "original\n");
        file_put_contents($install.'/api.php', "upstream-change\n");

        // Make the stash differ from base on the same line
        file_put_contents($stash.'/api.php', "user-change\n");

        $installer->callMergeStash($stash, $base, $install);

        $result = file_get_contents($install.'/api.php');
        $this->assertStringContainsString('<<<<<<<', $result);

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    /**
     * `git merge-file` refuses binary files with a non-zero exit even when nothing differs, which
     * read as a conflict: every module image showed as conflicted after an update.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function binaryFilesOnlyOneSideChanged(): array
    {
        $old = "\x89PNG\x00\x01old";
        $new = "\x89PNG\x00\x02new";

        return [
            'nobody changed it' => [$old, $old, $old, $old],
            'only upstream changed it' => [$old, $old, $new, $new],
            'only the user changed it' => [$new, $old, $old, $new],
            'both made the same change' => [$new, $old, $new, $new],
        ];
    }

    #[DataProvider('binaryFilesOnlyOneSideChanged')]
    public function test_merge_stash_reports_no_conflict_when_only_one_side_changed_a_binary_file(
        string $user,
        string $original,
        string $upstream,
        string $expected,
    ): void {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->never())->method('writeError');
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();
        file_put_contents($stash.'/logo.png', $user);
        file_put_contents($base.'/logo.png', $original);
        file_put_contents($install.'/logo.png', $upstream);

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame($expected, file_get_contents($install.'/logo.png'));

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function binaryPrefixes(): array
    {
        return [
            'an image' => ["\x89PNG\x00\n"],
            // `git merge-file` only looks at the first 8000 bytes, so it writes markers into this one
            'a file that starts as text' => ["%PDF-1.7\n".str_repeat("% text\n", 1500)."\x00\n"],
        ];
    }

    #[DataProvider('binaryPrefixes')]
    public function test_merge_stash_keeps_the_apps_binary_and_saves_the_modules_next_to_it(string $prefix): void
    {
        $messages = [];
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())->method('writeError')
            ->willReturnCallback(function (string $message) use (&$messages) {
                $messages[] = $message;
            });

        $repo = $this->makeTempDir();
        $install = $repo.'/modules/blog';
        mkdir($install, 0755, true);
        (new Process(['git', 'init'], $repo))->mustRun();
        file_put_contents($install.'/logo.png', $prefix."app\n");
        (new Process(['git', 'add', '.'], $repo))->mustRun();

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        file_put_contents($stash.'/logo.png', $prefix."app\n");
        file_put_contents($base.'/logo.png', $prefix."original\n");
        file_put_contents($install.'/logo.png', $prefix."module\n");

        (new TestableInstaller($io, null))->callMergeStash($stash, $base, $install);

        $this->assertSame($prefix."app\n", file_get_contents($install.'/logo.png'));
        $this->assertSame('', (new Process(['git', 'ls-files', '--unmerged'], $repo))->mustRun()->getOutput());
        $this->assertFileExists($install.'/logo.png.upstream');
        $this->assertSame($prefix."module\n", file_get_contents($install.'/logo.png.upstream'));
        $this->assertStringContainsString('logo.png.upstream', $messages[0]);
        $this->assertStringNotContainsString('markers', $messages[0]);

        $fs = new Filesystem;
        $fs->remove([$stash, $base, $repo]);
    }

    public function test_merge_stash_never_overwrites_a_file_saved_next_to_a_binary(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();
        // The app holds a file of that name, and the new version ships the next one.
        file_put_contents($stash.'/logo.png', "\x00app");
        file_put_contents($stash.'/logo.png.upstream', "\x00kept from an earlier update");
        file_put_contents($base.'/logo.png', "\x00original");
        file_put_contents($install.'/logo.png', "\x00module");
        file_put_contents($install.'/logo.png.upstream-2', "\x00shipped by the module");

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame("\x00app", file_get_contents($install.'/logo.png'));
        $this->assertSame("\x00kept from an earlier update", file_get_contents($install.'/logo.png.upstream'));
        $this->assertSame("\x00shipped by the module", file_get_contents($install.'/logo.png.upstream-2'));
        $this->assertFileExists($install.'/logo.png.upstream-3');
        $this->assertSame("\x00module", file_get_contents($install.'/logo.png.upstream-3'));

        $fs = new Filesystem;
        $fs->remove([$stash, $base, $install]);
    }

    public function test_merge_stash_reuses_the_saved_copy_when_it_is_the_same_file(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();
        file_put_contents($stash.'/logo.png', "\x00app");
        file_put_contents($stash.'/logo.png.upstream', "\x00module");
        file_put_contents($base.'/logo.png', "\x00original");
        file_put_contents($install.'/logo.png', "\x00module");

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame("\x00app", file_get_contents($install.'/logo.png'));
        $this->assertSame("\x00module", file_get_contents($install.'/logo.png.upstream'));
        $this->assertFileDoesNotExist($install.'/logo.png.upstream-2');

        $fs = new Filesystem;
        $fs->remove([$stash, $base, $install]);
    }

    public function test_merge_stash_never_writes_a_binary_through_a_symlink(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();
        file_put_contents($stash.'/logo.png', "\x00app");
        file_put_contents($base.'/logo.png', "\x00original");
        file_put_contents($install.'/logo.png', "\x00module");
        symlink($base.'/outside', $install.'/logo.png.upstream');

        $installer->callMergeStash($stash, $base, $install);

        $this->assertFileDoesNotExist($base.'/outside');
        $this->assertSame("\x00module", file_get_contents($install.'/logo.png.upstream-2'));

        $fs = new Filesystem;
        $fs->remove([$stash, $base, $install]);
    }

    public function test_merge_stash_replaces_a_binary_the_new_version_made_a_symlink(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();
        file_put_contents($stash.'/logo.png', "\x00app");
        file_put_contents($base.'/logo.png', "\x00original");
        file_put_contents($install.'/shared.png', "\x00module");
        symlink($install.'/shared.png', $install.'/logo.png');

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame("\x00module", file_get_contents($install.'/shared.png'));
        $this->assertSame("\x00app", file_get_contents($install.'/logo.png'));

        $fs = new Filesystem;
        $fs->remove([$stash, $base, $install]);
    }

    public function test_stage_conflict_in_index_registers_git_conflict_stages(): void
    {
        $repo = sys_get_temp_dir().'/conflict-index-test-'.uniqid('', true);
        mkdir($repo.'/modules/auth', 0755, true);

        (new Process(['git', 'init'], $repo))->mustRun();
        (new Process(['git', 'config', 'user.email', 'test@test.com'], $repo))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Test'], $repo))->mustRun();

        // Commit an initial file so the index has a known baseline
        file_put_contents($repo.'/modules/auth/api.php', "original\n");
        (new Process(['git', 'add', '.'], $repo))->mustRun();
        (new Process(['git', 'commit', '-m', 'init'], $repo))->mustRun();

        // Simulate the three versions available at conflict time
        $oursFile = sys_get_temp_dir().'/ours-'.uniqid('', true).'.php';
        $baseFile = sys_get_temp_dir().'/base-'.uniqid('', true).'.php';
        file_put_contents($oursFile, "user-change\n");
        file_put_contents($baseFile, "original\n");
        // The install-path file holds upstream content (not yet overwritten by merge result)
        file_put_contents($repo.'/modules/auth/api.php', "upstream-change\n");

        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->callStageConflictInIndex(
            $oursFile,
            $baseFile,
            $repo.'/modules/auth/api.php',
            $repo.'/modules/auth',
            'api.php'
        );

        $lsFiles = new Process(['git', 'ls-files', '--stage', 'modules/auth/api.php'], $repo);
        $lsFiles->run();
        $output = $lsFiles->getOutput();

        // ls-files --stage format: "<mode> <sha> <stage>\t<path>"
        $this->assertStringContainsString(" 1\t", $output, 'Stage 1 (base) should be registered');
        $this->assertStringContainsString(" 2\t", $output, 'Stage 2 (ours) should be registered');
        $this->assertStringContainsString(" 3\t", $output, 'Stage 3 (theirs) should be registered');

        unlink($oursFile);
        unlink($baseFile);
        (new Filesystem)->remove($repo);
    }

    public function test_merge_stash_keeps_user_added_files(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();

        // File only in stash (user added it, never in original dist)
        file_put_contents($stash.'/user-added.php', '<?php // user file');

        $installer->callMergeStash($stash, $base, $install);

        $this->assertFileExists($install.'/user-added.php');
        $this->assertSame('<?php // user file', file_get_contents($install.'/user-added.php'));

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    public function test_merge_stash_keeps_a_directory_the_new_version_put_in_place_of_a_binary(): void
    {
        $io = $this->createMock(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();
        file_put_contents($stash.'/logo', "\x00mine");
        file_put_contents($base.'/logo', "\x00original");
        mkdir($install.'/logo');
        file_put_contents($install.'/logo/dark.png', "\x00module");

        $installer->callMergeStash($stash, $base, $install);

        $this->assertSame("\x00module", file_get_contents($install.'/logo/dark.png'));
        $this->assertFileDoesNotExist($install.'/logo.upstream');

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    public function test_merge_stash_respects_upstream_deletions(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);

        $stash = $this->makeTempDir();
        $base = $this->makeTempDir();
        $install = $this->makeTempDir();

        // File exists in stash and base but upstream removed it (not in install)
        file_put_contents($stash.'/deleted-upstream.php', 'old content');
        file_put_contents($base.'/deleted-upstream.php', 'old content');
        // Intentionally NOT present in $install

        $installer->callMergeStash($stash, $base, $install);

        $this->assertFileDoesNotExist($install.'/deleted-upstream.php');

        $fs = new Filesystem;
        $fs->remove($stash);
        $fs->remove($base);
        $fs->remove($install);
    }

    // -------------------------------------------------------------------------
    // restoreStash
    // -------------------------------------------------------------------------

    public function test_restore_stash_renames_stash_back_when_original_path_missing(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => sys_get_temp_dir()]);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);

        $stash = sys_get_temp_dir().'/module-stash-restore-test-'.uniqid('', true);
        mkdir($stash);
        file_put_contents($stash.'/custom.php', '<?php // user file');

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');

        // The original install path does not exist (was cleared during update)
        $originalPath = $installer->getInstallPath($pkg);
        $this->assertDirectoryDoesNotExist($originalPath);

        $installer->callRestoreStash($stash, $pkg);

        $this->assertDirectoryDoesNotExist($stash);
        $this->assertDirectoryExists($originalPath);
        $this->assertFileExists($originalPath.'/custom.php');

        (new Filesystem)->remove($originalPath);
    }

    public function test_restore_stash_discards_stash_when_original_path_already_exists(): void
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);

        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => sys_get_temp_dir()]);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);

        $pkg = new Package('saucebase/already-there', '1.0.0.0', '1.0.0');

        // Pre-create the original path (partial update left it behind)
        $originalPath = $installer->getInstallPath($pkg);
        mkdir($originalPath, 0755, true);
        file_put_contents($originalPath.'/partial.php', 'partial');

        $stash = sys_get_temp_dir().'/module-stash-discard-test-'.uniqid('', true);
        mkdir($stash);
        file_put_contents($stash.'/custom.php', '<?php // user file');

        $installer->callRestoreStash($stash, $pkg);

        // Stash was discarded, original path (with partial content) remains
        $this->assertDirectoryDoesNotExist($stash);
        $this->assertDirectoryExists($originalPath);
        $this->assertFileExists($originalPath.'/partial.php');

        (new Filesystem)->remove($originalPath);
    }

    // -------------------------------------------------------------------------
    // isPathRepository
    // -------------------------------------------------------------------------

    public function test_is_path_repository_returns_true_when_dist_type_is_path_and_install_path_is_symlink(): void
    {
        $baseDir = sys_get_temp_dir().'/path-repo-symlink-'.uniqid('', true);
        $target = $baseDir.'/source';
        mkdir($target, 0755, true);
        symlink($target, $baseDir.'/test-module');

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertTrue($installer->callIsPathRepository($pkg));

        (new Filesystem)->remove($baseDir);
    }

    public function test_is_path_repository_returns_false_when_dist_type_is_path_but_install_path_is_real_directory(): void
    {
        // Bug scenario: module installed from Packagist lands in modules/ as a real directory.
        $baseDir = sys_get_temp_dir().'/path-repo-realdir-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertFalse($installer->callIsPathRepository($pkg));

        (new Filesystem)->remove($baseDir);
    }

    public function test_is_path_repository_returns_false_when_dist_type_is_path_but_install_path_does_not_exist(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $pkg = new Package('saucebase/nonexistent-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertFalse($installer->callIsPathRepository($pkg));
    }

    public function test_is_path_repository_returns_true_when_dist_type_is_path_and_install_path_has_git_dir(): void
    {
        $baseDir = sys_get_temp_dir().'/path-repo-gitclone-'.uniqid('', true);
        mkdir($baseDir.'/test-module/.git', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertTrue($installer->callIsPathRepository($pkg));

        (new Filesystem)->remove($baseDir);
    }

    public function test_is_path_repository_returns_false_for_non_path_dist_types(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        foreach (['zip', 'tar', null] as $distType) {
            $pkg = $this->createStub(PackageInterface::class);
            $pkg->method('getDistType')->willReturn($distType);
            $this->assertFalse($installer->callIsPathRepository($pkg), "Expected false for distType=$distType");
        }
    }

    // -------------------------------------------------------------------------
    // install() path-repository guard
    // -------------------------------------------------------------------------

    public function test_install_logs_skip_message_and_returns_promise_for_path_repo(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Skipping install'));

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;

        $promise = $installer->install($repo, $pkg);

        $this->assertNotNull($promise);
    }

    public function test_install_registers_package_in_repo_when_not_already_present_for_path_repo(): void
    {
        $io = $this->createStub(IOInterface::class);

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->install($repo, $pkg);
    }

    public function test_install_does_not_register_package_in_repo_when_already_present_for_path_repo(): void
    {
        $io = $this->createStub(IOInterface::class);

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(true);
        $repo->expects($this->never())->method('addPackage');

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->install($repo, $pkg);
    }

    // -------------------------------------------------------------------------
    // install() locally-tracked guard (distType='zip', physical .git check)
    // -------------------------------------------------------------------------

    public function test_install_skips_when_install_path_is_locally_tracked(): void
    {
        $baseDir = sys_get_temp_dir().'/install-tracked-'.uniqid('', true);
        mkdir($baseDir.'/test-module/.git', 0755, true);

        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Skipping install for locally tracked'));

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('zip');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($io, $composer);
        $promise = $installer->install($repo, $pkg);

        $this->assertNotNull($promise);

        (new Filesystem)->remove($baseDir);
    }

    // -------------------------------------------------------------------------
    // update() path-repository guard
    // -------------------------------------------------------------------------

    public function test_update_logs_skip_message_and_returns_promise_for_path_repo(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Skipping update'));

        $initial = $this->createStub(PackageInterface::class);

        $target = $this->createStub(PackageInterface::class);
        $target->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;

        $promise = $installer->update($repo, $initial, $target);

        $this->assertNotNull($promise);
    }

    public function test_update_registers_package_in_repo_when_not_already_present_for_path_repo(): void
    {
        $io = $this->createStub(IOInterface::class);

        $initial = $this->createStub(PackageInterface::class);

        $target = $this->createStub(PackageInterface::class);
        $target->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->never())->method('removePackage');
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->update($repo, $initial, $target);
    }

    public function test_update_replaces_initial_with_target_in_repo_for_path_repo(): void
    {
        $io = $this->createStub(IOInterface::class);

        $initial = $this->createStub(PackageInterface::class);

        $target = $this->createStub(PackageInterface::class);
        $target->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')
            ->willReturnCallback(fn (PackageInterface $pkg) => $pkg === $initial);
        $repo->expects($this->once())->method('removePackage')->with($initial);
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->update($repo, $initial, $target);
    }

    public function test_update_does_not_register_package_in_repo_when_already_present_for_path_repo(): void
    {
        $io = $this->createStub(IOInterface::class);

        $initial = $this->createStub(PackageInterface::class);

        $target = $this->createStub(PackageInterface::class);
        $target->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(true);
        $repo->expects($this->once())->method('removePackage')->with($initial);
        $repo->expects($this->never())->method('addPackage');

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->update($repo, $initial, $target);
    }

    // -------------------------------------------------------------------------
    // uninstall() path-repository guard
    // -------------------------------------------------------------------------

    public function test_uninstall_logs_skip_message_and_removes_package_from_repo(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Skipping uninstall'));

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(true);
        $repo->expects($this->once())->method('removePackage')->with($pkg);

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->uninstall($repo, $pkg);
    }

    public function test_uninstall_skips_remove_package_when_package_not_in_repo(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())->method('write');

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->never())->method('removePackage');

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = true;
        $installer->uninstall($repo, $pkg);
    }

    // -------------------------------------------------------------------------
    // update() locally-tracked guard (distType='zip', physical .git check)
    // -------------------------------------------------------------------------

    public function test_update_skips_when_install_path_is_locally_tracked(): void
    {
        $baseDir = sys_get_temp_dir().'/update-tracked-'.uniqid('', true);
        mkdir($baseDir.'/test-module/.git', 0755, true);

        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Skipping update for locally tracked'));

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturnOnConsecutiveCalls(true, false);
        $repo->expects($this->once())->method('removePackage');
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($io, $composer);
        $promise = $installer->update($repo, $initial, $target);

        $this->assertNotNull($promise);

        (new Filesystem)->remove($baseDir);
    }

    // -------------------------------------------------------------------------
    // update() merge-strategy guard for path-type initial packages
    // -------------------------------------------------------------------------

    public function test_update_skips_base_download_and_delegates_repo_manually_when_initial_is_path_type(): void
    {
        $baseDir = sys_get_temp_dir().'/update-path-initial-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('path');

        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturnCallback(fn ($p) => $p === $initial);
        $repo->expects($this->once())->method('removePackage')->with($initial);
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);
        $installer->update($repo, $initial, $target);

        $this->assertFalse($installer->downloadBaseInvoked);

        (new Filesystem)->remove($baseDir);
    }

    public function test_update_downloads_base_and_does_direct_repo_tracking_when_initial_is_not_path_type(): void
    {
        $baseDir = sys_get_temp_dir().'/update-zip-initial-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');

        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturnCallback(fn ($p) => $p === $initial);
        $repo->expects($this->once())->method('removePackage')->with($initial);
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);
        $installer->update($repo, $initial, $target);

        $this->assertTrue($installer->downloadBaseInvoked);

        (new Filesystem)->remove($baseDir);
    }

    /**
     * A module already at its newest version is locked as the app's own `modules/*` folder, and a fresh
     * `composer install` registers it as that, so $initial no longer says where its original came from.
     *
     * @param  list<array{string, string}>  $offered  dist type and version of each package the repositories have
     */
    #[DataProvider('mergeBasesOfAModuleLockedAsItsOwnFolder')]
    public function test_update_of_a_module_locked_as_its_own_folder_merges_from_the_published_version(array $offered, string $version, string $strategy, ?string $base, bool $warns): void
    {
        $baseDir = sys_get_temp_dir().'/update-path-lock-'.uniqid('', true);
        $module = $baseDir.'/test-module';
        mkdir($module, 0755, true);
        file_put_contents($module.'/edited.txt', 'mine');

        $package = function (string $dist, string $version): Package {
            $package = new Package('saucebase/test-module', (new VersionParser)->normalize($version), $version);
            $package->setDistType($dist);

            return $package;
        };

        $repositories = $this->createStub(RepositoryManager::class);
        $repositories->method('findPackages')->willReturn(array_map(fn (array $offer) => $package(...$offer), $offered));
        $composer = $this->createStub(Composer::class);
        $composer->method('getRepositoryManager')->willReturn($repositories);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir, 'module-update-strategy' => $strategy]);
        $composer->method('getPackage')->willReturn($root);

        $io = new BufferIO;
        $installer = new TestableInstaller($io, $composer);
        $installer->onDownloadBase = fn (string $path) => file_put_contents($path.'/edited.txt', 'original');
        $installer->onDownloadFresh = function (string $path) {
            mkdir($path);
            file_put_contents($path.'/edited.txt', 'original');
        };
        $error = null;
        $installer->update($this->createStub(InstalledRepositoryInterface::class), $package('path', $version), $package('zip', '2.0.0'))
            ->then(null, function (\Throwable $e) use (&$error) {
                $error = $e;
            });

        $this->assertNull($error);
        $this->assertSame($base, $installer->base?->getDistType());
        $this->assertSame($base === null ? 'original' : 'mine', file_get_contents($module.'/edited.txt'));
        $this->assertSame($warns, str_contains($io->getOutput(), 'could not be merged'));

        (new Filesystem)->remove($baseDir);
    }

    public function test_the_module_folder_is_put_back_when_its_original_cannot_be_downloaded(): void
    {
        $baseDir = sys_get_temp_dir().'/update-no-base-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/edited.txt', 'mine');

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);
        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');
        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);
        // Composer's ZipDownloader throws at once, not through its promise, when PHP can't unzip.
        $installer->onDownloadBase = fn () => throw new \RuntimeException('no unzip');

        $error = null;
        try {
            $installer->update($this->createStub(InstalledRepositoryInterface::class), $initial, $target)
                ->then(null, function (\Throwable $e) use (&$error) {
                    $error = $e;
                });
        } catch (\RuntimeException $e) {
            $error = $e;
        }

        $this->assertSame('no unzip', $error?->getMessage());
        $this->assertFileExists($baseDir.'/test-module/edited.txt');

        (new Filesystem)->remove($baseDir);
    }

    public static function mergeBasesOfAModuleLockedAsItsOwnFolder(): iterable
    {
        yield 'published' => [[['path', '1.0.0'], ['zip', '1.0.0']], '1.0.0', 'merge', 'zip', false];
        yield 'only the folder has it' => [[['path', '1.0.0']], '1.0.0', 'merge', null, true];
        yield 'a branch may have moved on since' => [[['zip', 'dev-main']], 'dev-main', 'merge', null, true];
        yield 'overwrite needs no base' => [[['zip', '1.0.0']], '1.0.0', 'overwrite', null, false];
    }

    // -------------------------------------------------------------------------
    // isInstalledModuleResolvedAsPath
    // -------------------------------------------------------------------------

    public function test_is_installed_module_resolved_as_path_returns_true_for_real_dir_with_path_dist(): void
    {
        $baseDir = sys_get_temp_dir().'/is-installed-real-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertTrue($installer->callIsInstalledModuleResolvedAsPath($pkg));

        (new Filesystem)->remove($baseDir);
    }

    public function test_is_installed_module_resolved_as_path_returns_false_for_symlink(): void
    {
        $baseDir = sys_get_temp_dir().'/is-installed-symlink-'.uniqid('', true);
        $target = sys_get_temp_dir().'/is-installed-symlink-src-'.uniqid('', true);
        mkdir($target, 0755, true);
        mkdir($baseDir, 0755, true);
        symlink($target, $baseDir.'/test-module');

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertFalse($installer->callIsInstalledModuleResolvedAsPath($pkg));

        (new Filesystem)->remove($baseDir);
        (new Filesystem)->remove($target);
    }

    public function test_is_installed_module_resolved_as_path_returns_false_for_git_dir(): void
    {
        $baseDir = sys_get_temp_dir().'/is-installed-git-'.uniqid('', true);
        mkdir($baseDir.'/test-module/.git', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $this->assertFalse($installer->callIsInstalledModuleResolvedAsPath($pkg));

        (new Filesystem)->remove($baseDir);
    }

    public function test_is_installed_module_resolved_as_path_returns_false_for_non_path_dist(): void
    {
        $baseDir = sys_get_temp_dir().'/is-installed-zip-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('zip');

        $this->assertFalse($installer->callIsInstalledModuleResolvedAsPath($pkg));

        (new Filesystem)->remove($baseDir);
    }

    // -------------------------------------------------------------------------
    // resolveRegistrationTarget
    // -------------------------------------------------------------------------

    public function test_resolve_registration_target_copies_non_path_dist_from_initial(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');
        $initial->setDistUrl('https://api.github.com/repos/saucebase-dev/blog/zipball/abc123');
        $initial->setDistReference('abc123');

        $target = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target->setDistType('path');
        $target->setDistUrl('modules/test-module');

        $result = $installer->callResolveRegistrationTarget($initial, $target);

        $this->assertSame('zip', $result->getDistType());
        $this->assertSame($initial->getDistUrl(), $result->getDistUrl());
        $this->assertSame($initial->getDistReference(), $result->getDistReference());
        $this->assertNotSame($target, $result, 'should return a clone, not mutate the original');
    }

    public function test_resolve_registration_target_returns_target_unchanged_when_initial_is_also_path(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('path');

        $target = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target->setDistType('path');
        $target->setDistUrl('modules/test-module');

        $result = $installer->callResolveRegistrationTarget($initial, $target);

        $this->assertSame($target, $result);
        $this->assertSame('path', $result->getDistType());
    }

    // -------------------------------------------------------------------------
    // update() — isInstalledModuleResolvedAsPath guard
    // -------------------------------------------------------------------------

    public function test_update_does_not_crash_when_target_is_installed_module_resolved_as_path(): void
    {
        $baseDir = sys_get_temp_dir().'/update-path-crash-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');

        $target = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target->setDistType('path');
        $target->setDistUrl($baseDir.'/test-module');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);

        $resolved = false;
        $installer->update($repo, $initial, $target)->then(function () use (&$resolved) {
            $resolved = true;
        });

        $this->assertTrue($resolved);
        $this->assertFalse($installer->downloadBaseInvoked, 'should not attempt to download base');

        (new Filesystem)->remove($baseDir);
    }

    public function test_update_does_not_stash_module_dir_when_target_is_installed_module_resolved_as_path(): void
    {
        $baseDir = sys_get_temp_dir().'/update-path-nostash-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/file.php', '<?php // user edit');

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');

        $target = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target->setDistType('path');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);
        $installer->update($repo, $initial, $target);

        $this->assertDirectoryExists($baseDir.'/test-module', 'module dir must not be stashed or removed');
        $this->assertFileExists($baseDir.'/test-module/file.php', 'user files must survive');

        (new Filesystem)->remove($baseDir);
    }

    public function test_update_preserves_dist_info_from_initial_when_target_is_installed_module_resolved_as_path(): void
    {
        $baseDir = sys_get_temp_dir().'/update-path-distfix-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');
        $initial->setDistUrl('https://api.github.com/repos/saucebase-dev/test/zipball/abc');
        $initial->setDistReference('abc');

        $target = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target->setDistType('path');
        $target->setDistUrl($baseDir.'/test-module');

        $registered = null;
        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->once())->method('addPackage')->willReturnCallback(
            function (PackageInterface $p) use (&$registered) {
                $registered = $p;
            }
        );

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);
        $installer->update($repo, $initial, $target);

        $this->assertNotNull($registered);
        $this->assertSame('zip', $registered->getDistType(), 'lock must record zip dist, not path');
        $this->assertSame($initial->getDistUrl(), $registered->getDistUrl());

        (new Filesystem)->remove($baseDir);
    }

    public function test_update_keeps_path_dist_when_initial_is_also_path_type(): void
    {
        $baseDir = sys_get_temp_dir().'/update-path-both-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('path');

        $target = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $target->setDistType('path');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->once())->method('addPackage');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);

        $resolved = false;
        $installer->update($repo, $initial, $target)->then(function () use (&$resolved) {
            $resolved = true;
        });

        $this->assertTrue($resolved, 'must not throw when both initial and target are path type');

        (new Filesystem)->remove($baseDir);
    }

    // -------------------------------------------------------------------------
    // install() — installed-module-as-path guard
    // -------------------------------------------------------------------------

    public function test_install_skips_download_when_module_dir_exists_with_path_dist(): void
    {
        $baseDir = sys_get_temp_dir().'/install-path-exists-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/composer.json', '{}');

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->once())->method('addPackage');

        $resolved = false;
        $installer->install($repo, $pkg)->then(function () use (&$resolved) {
            $resolved = true;
        });

        $this->assertTrue($resolved);
        $this->assertFalse($installer->parentInstallInvoked, 'parentInstall must not be called when dir already exists');

        (new Filesystem)->remove($baseDir);
    }

    public function test_install_falls_through_to_parent_when_module_dir_absent_with_path_dist(): void
    {
        $baseDir = sys_get_temp_dir().'/install-path-absent-'.uniqid('', true);
        mkdir($baseDir, 0755, true); // base exists but test-module subdir does NOT

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);

        $installer->install($repo, $pkg);

        $this->assertTrue($installer->parentInstallInvoked, 'parentInstall must be called when dir is absent');

        (new Filesystem)->remove($baseDir);
    }

    public function test_install_does_not_overwrite_existing_module_dir_from_dist(): void
    {
        // Production deploy: app repo carries modules/ in git, vendor/ is empty, so composer
        // treats every module as a fresh install. Without a guard the dist download would
        // restore files the user deleted locally and clobber their edits.
        $baseDir = sys_get_temp_dir().'/install-dist-exists-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/composer.json', '{}');

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('zip');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);
        $repo->expects($this->once())->method('addPackage');

        $resolved = false;
        $installer->install($repo, $pkg)->then(function () use (&$resolved) {
            $resolved = true;
        });

        $this->assertTrue($resolved);
        $this->assertFalse($installer->parentInstallInvoked, 'parentInstall must not run over an existing module dir');

        (new Filesystem)->remove($baseDir);
    }

    public function test_install_downloads_when_existing_module_dir_is_empty(): void
    {
        $baseDir = sys_get_temp_dir().'/install-dist-empty-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);

        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('zip');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);

        $installer->install($repo, $pkg);

        $this->assertTrue($installer->parentInstallInvoked, 'an empty leftover dir must not block the download');

        (new Filesystem)->remove($baseDir);
    }

    // -------------------------------------------------------------------------
    // getSelectedFramework
    // -------------------------------------------------------------------------

    public function test_reads_the_project_config_from_saucebase_json(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $path = (new \ReflectionMethod($installer, 'getSaucebaseJsonPath'))->invoke($installer);

        $this->assertSame(getcwd().'/saucebase.json', $path);
    }

    public function test_get_selected_framework_returns_null_when_saucebase_json_missing(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->setSaucebaseJsonPath('/nonexistent/path/saucebase.json');

        $this->assertNull($installer->callGetSelectedFramework());
    }

    public function test_get_selected_framework_returns_null_when_framework_key_is_null(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => null]));

        $this->assertNull($installer->callGetSelectedFramework());
    }

    public function test_get_selected_framework_returns_null_when_json_is_invalid(): void
    {
        $path = sys_get_temp_dir().'/saucebase-invalid-'.uniqid('', true).'.json';
        file_put_contents($path, 'not-valid-json{{{');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->setSaucebaseJsonPath($path);

        $this->assertNull($installer->callGetSelectedFramework());

        unlink($path);
    }

    public function test_get_selected_framework_returns_null_when_dev_mode_is_true(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue', 'contributor' => true]));

        $this->assertNull($installer->callGetSelectedFramework());
    }

    public function test_get_selected_framework_returns_vue_when_set(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue']));

        $this->assertSame('vue', $installer->callGetSelectedFramework());
    }

    public function test_get_selected_framework_returns_react_when_set(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'react']));

        $this->assertSame('react', $installer->callGetSelectedFramework());
    }

    public function test_get_selected_framework_returns_null_for_unknown_framework(): void
    {
        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);

        foreach (['angular', 'solid', '../etc', '/abs', 'Vue', ''] as $unknown) {
            $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => $unknown]));
            $this->assertNull($installer->callGetSelectedFramework(), "Expected null for framework='$unknown'");
        }
    }

    // -------------------------------------------------------------------------
    // copyFrameworkFiles
    // -------------------------------------------------------------------------

    public function test_copy_framework_files_silent_skips_when_no_resources_js_dir(): void
    {
        $baseDir = sys_get_temp_dir();
        // Package 'saucebase/no-js' → install path = $baseDir/no-js (no resources/js inside)
        $moduleDir = $baseDir.'/no-js';
        mkdir($moduleDir, 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue']));

        $pkg = new Package('saucebase/no-js', '1.0.0.0', '1.0.0');

        // No resources/js dir — should not throw and should not create anything
        $installer->callCopyFrameworkFiles($pkg);

        $this->assertDirectoryDoesNotExist($moduleDir.'/resources/js');

        (new Filesystem)->remove($moduleDir);
    }

    public function test_copy_framework_files_silent_skips_when_framework_is_null(): void
    {
        $baseDir = sys_get_temp_dir();
        // Package 'saucebase/skip-module' → install path = $baseDir/skip-module
        $moduleDir = $baseDir.'/skip-module';
        $jsRoot = $moduleDir.'/resources/js';
        mkdir($jsRoot.'/vue', 0755, true);
        file_put_contents($jsRoot.'/vue/app.ts', 'content');

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $installer->setSaucebaseJsonPath('/nonexistent/saucebase.json'); // framework = null

        $pkg = new Package('saucebase/skip-module', '1.0.0.0', '1.0.0');

        $installer->callCopyFrameworkFiles($pkg);

        // Framework subdirs must be untouched — no flattening occurred
        $this->assertDirectoryExists($jsRoot.'/vue');
        $this->assertFileDoesNotExist($jsRoot.'/app.ts');

        (new Filesystem)->remove($moduleDir);
    }

    public function test_copy_framework_files_hard_fails_when_framework_subdir_missing(): void
    {
        $baseDir = sys_get_temp_dir();
        // Package 'saucebase/vue-only' → module dir 'vue-only' → install path = $baseDir/vue-only
        $moduleDir = $baseDir.'/vue-only';
        mkdir($moduleDir.'/resources/js', 0755, true);

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'react']));

        $pkg = new Package('saucebase/vue-only', '1.0.0.0', '1.0.0');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/does not support react/');

        try {
            $installer->callCopyFrameworkFiles($pkg);
        } finally {
            (new Filesystem)->remove($moduleDir);
        }
    }

    public function test_copy_framework_files_flattens_files_and_removes_framework_subdirs(): void
    {
        $baseDir = sys_get_temp_dir();
        // Package 'saucebase/flatten-test' → module dir 'flatten-test' → install path = $baseDir/flatten-test
        $moduleDir = $baseDir.'/flatten-test';
        $jsRoot = $moduleDir.'/resources/js';
        mkdir($jsRoot.'/vue/pages', 0755, true);
        mkdir($jsRoot.'/react', 0755, true);
        file_put_contents($jsRoot.'/vue/app.ts', 'vue app');
        file_put_contents($jsRoot.'/vue/pages/Login.vue', 'login page');
        file_put_contents($jsRoot.'/react/app.tsx', 'react app');

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue']));

        $pkg = new Package('saucebase/flatten-test', '1.0.0.0', '1.0.0');

        $installer->callCopyFrameworkFiles($pkg);

        $this->assertFileExists($jsRoot.'/app.ts');
        $this->assertSame('vue app', file_get_contents($jsRoot.'/app.ts'));
        $this->assertFileExists($jsRoot.'/pages/Login.vue');
        $this->assertDirectoryDoesNotExist($jsRoot.'/vue');
        $this->assertDirectoryDoesNotExist($jsRoot.'/react');

        (new Filesystem)->remove($moduleDir);
    }

    public function test_flattening_keeps_relative_imports_pointing_at_shared_files(): void
    {
        $baseDir = sys_get_temp_dir();
        $moduleDir = $baseDir.'/relative-imports';
        $jsRoot = $moduleDir.'/resources/js';
        mkdir($jsRoot.'/vue/components', 0755, true);
        mkdir($jsRoot.'/lib', 0755, true);
        file_put_contents($jsRoot.'/lib/money.ts', 'export const money = 1;');
        file_put_contents($jsRoot.'/vue/app.ts', implode("\n", [
            "import { branding } from '../branding';",
            "import Card from './components/Card.vue';",
        ]));
        file_put_contents($jsRoot.'/vue/components/Card.vue', implode("\n", [
            "import { money } from '../../lib/money';",
            "import type { Plan } from '../../types';",
            "import Other from './Other.vue';",
            "import { helper } from '../helper';",
            "const lazy = () => import('../../lib/money');",
        ]));

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue']));

        $installer->callCopyFrameworkFiles(new Package('saucebase/relative-imports', '1.0.0.0', '1.0.0'));

        // The file moved up one folder, so an import that left the framework folder is one step shorter.
        $this->assertSame(implode("\n", [
            "import { branding } from './branding';",
            "import Card from './components/Card.vue';",
        ]), file_get_contents($jsRoot.'/app.ts'));

        // Imports that stayed inside the framework folder moved with the file and are untouched.
        $this->assertSame(implode("\n", [
            "import { money } from '../lib/money';",
            "import type { Plan } from '../types';",
            "import Other from './Other.vue';",
            "import { helper } from '../helper';",
            "const lazy = () => import('../lib/money');",
        ]), file_get_contents($jsRoot.'/components/Card.vue'));

        (new Filesystem)->remove($moduleDir);
    }

    public function test_copy_framework_files_removes_all_known_framework_subdirs(): void
    {
        $baseDir = sys_get_temp_dir();
        // Package 'saucebase/multi-fw' → install path = $baseDir/multi-fw
        $moduleDir = $baseDir.'/multi-fw';
        $jsRoot = $moduleDir.'/resources/js';
        mkdir($jsRoot.'/vue', 0755, true);
        mkdir($jsRoot.'/react', 0755, true);
        file_put_contents($jsRoot.'/vue/app.ts', 'vue app');
        file_put_contents($jsRoot.'/react/app.tsx', 'react app');

        $installer = $this->makeInstallerWithModuleDir($baseDir);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue']));

        $pkg = new Package('saucebase/multi-fw', '1.0.0.0', '1.0.0');
        $installer->callCopyFrameworkFiles($pkg);

        $this->assertFileExists($jsRoot.'/app.ts');
        $this->assertDirectoryDoesNotExist($jsRoot.'/vue');
        $this->assertDirectoryDoesNotExist($jsRoot.'/react');

        (new Filesystem)->remove($moduleDir);
    }

    public function test_flatten_framework_files_is_callable_on_arbitrary_path(): void
    {
        $jsRoot = sys_get_temp_dir().'/flatten-direct-'.uniqid('', true);
        mkdir($jsRoot.'/vue/pages', 0755, true);
        mkdir($jsRoot.'/react', 0755, true);
        file_put_contents($jsRoot.'/vue/app.ts', 'vue app');
        file_put_contents($jsRoot.'/vue/pages/Login.vue', 'login');
        file_put_contents($jsRoot.'/react/app.tsx', 'react app');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->callFlattenFrameworkFiles($jsRoot, 'vue');

        $this->assertFileExists($jsRoot.'/app.ts');
        $this->assertFileExists($jsRoot.'/pages/Login.vue');
        $this->assertDirectoryDoesNotExist($jsRoot.'/vue');
        $this->assertDirectoryDoesNotExist($jsRoot.'/react');

        (new Filesystem)->remove($jsRoot);
    }

    // -------------------------------------------------------------------------
    // Integration: install() invokes copyFrameworkFiles
    // -------------------------------------------------------------------------

    public function test_install_invokes_copy_framework_files_for_non_path_repo(): void
    {
        $io = $this->createStub(IOInterface::class);
        $installer = new TestableInstaller($io, null);
        $installer->setSaucebaseJsonPath('/nonexistent/saucebase.json'); // returns null → skips copy

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getDistType')->willReturn('zip');
        $pkg->method('getPrettyName')->willReturn('saucebase/auth');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(false);

        $resolved = false;
        $installer->install($repo, $pkg)->then(function () use (&$resolved) {
            $resolved = true;
        });

        $this->assertTrue($resolved);
        $this->assertTrue($installer->copyFrameworkFilesInvoked);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @param array<string, mixed> $data */
    private function writeSaucebaseJson(array $data): string
    {
        $path = sys_get_temp_dir().'/saucebase-'.uniqid('', true).'.json';
        file_put_contents($path, json_encode($data));

        return $path;
    }

    private function makeInstallerWithModuleDir(string $baseDir): TestableInstaller
    {
        $io = $this->createStub(IOInterface::class);
        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir]);
        $composer->method('getPackage')->willReturn($root);

        return new TestableInstaller($io, $composer);
    }

    // -------------------------------------------------------------------------
    // uninstall() skip-deletion-by-default guard (module-delete-on-remove)
    // -------------------------------------------------------------------------

    public function test_uninstall_skips_folder_deletion_by_default_and_removes_from_repo(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Keeping the module directory'));

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test-module');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(true);
        $repo->expects($this->once())->method('removePackage')->with($pkg);

        $installer = new TestableInstaller($io, null);
        $installer->forcePathRepository = false;
        $installer->uninstall($repo, $pkg);
    }

    /** Two vendors' modules of one name install to one folder; removing one leaves it for the other. */
    public function test_uninstall_keeps_a_folder_another_package_still_uses(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('vendor-b/billing'));

        $pkg = new Package('vendor-a/billing', '1.0.0.0', '1.0.0');
        $pkg->setType('saucebase-module');
        $other = new Package('vendor-b/billing', '1.0.0.0', '1.0.0');
        $other->setType('saucebase-module');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(true);
        $repo->method('getPackages')->willReturn([$pkg, $other]);
        $repo->expects($this->once())->method('removePackage')->with($pkg);

        $installer = $this->installerWithExtra([], $io);
        $installer->forcePathRepository = false;
        $installer->uninstall($repo, $pkg);
    }

    /** The folder is backed up before it goes, so removing it is the default. */
    public function test_should_delete_on_remove_by_default(): void
    {
        $this->assertTrue($this->installerWithExtra([])->callShouldDeleteOnRemove());
    }

    /** No backup, no deletion: with backups off the folder stays unless asked for. */
    public function test_should_keep_the_folder_when_backups_are_off(): void
    {
        $this->assertFalse($this->installerWithExtra(['module-backups' => 0])->callShouldDeleteOnRemove());
        $this->assertTrue($this->installerWithExtra(['module-backups' => 0, 'module-delete-on-remove' => true])->callShouldDeleteOnRemove());
    }

    public function test_should_keep_the_folder_when_told_to(): void
    {
        $this->assertFalse($this->installerWithExtra(['module-delete-on-remove' => false])->callShouldDeleteOnRemove());
    }

    /** A module someone turned into a git checkout is refused, not deleted. */
    public function test_uninstall_refuses_a_git_checkout(): void
    {
        $baseDir = sys_get_temp_dir().'/uninstall-git-'.uniqid('', true);
        mkdir($baseDir.'/test-module/.git', 0755, true);
        file_put_contents($baseDir.'/test-module/composer.json', '{}');

        $installer = $this->makeSafetyInstaller($baseDir);
        $installer->backupRoot = $baseDir.'/backups';
        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('zip');

        try {
            $repo = $this->createStub(InstalledRepositoryInterface::class);
            $repo->method('getPackages')->willReturn([]);
            $installer->uninstall($repo, $pkg);
            $this->fail('A git checkout was not refused.');
        } catch (ModuleInstallerException) {
            $this->assertDirectoryExists($baseDir.'/test-module/.git');
            $this->assertDirectoryDoesNotExist($baseDir.'/backups');
        }

        (new Filesystem)->remove($baseDir);
    }

    /** @param  array<string, mixed>  $extra */
    private function installerWithExtra(array $extra, ?IOInterface $io = null): TestableInstaller
    {
        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra($extra);
        $composer->method('getPackage')->willReturn($root);

        return new TestableInstaller($io, $composer);
    }

    public function test_should_delete_on_remove_returns_true_when_flag_enabled(): void
    {
        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-delete-on-remove' => true]);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller(null, $composer);
        $this->assertTrue($installer->callShouldDeleteOnRemove());
    }

    public function test_uninstall_path_repository_guard_takes_precedence_over_delete_flag(): void
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('write')
            ->with($this->stringContains('Skipping uninstall for path repository'));

        $pkg = $this->createStub(PackageInterface::class);
        $pkg->method('getPrettyName')->willReturn('saucebase/test-module');

        $repo = $this->createMock(InstalledRepositoryInterface::class);
        $repo->method('hasPackage')->willReturn(true);
        $repo->expects($this->once())->method('removePackage')->with($pkg);

        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-delete-on-remove' => true]);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($io, $composer);
        $installer->forcePathRepository = true;
        $installer->uninstall($repo, $pkg);
    }

    public function test_flatten_framework_files_removes_stale_root_file_from_other_framework(): void
    {
        $jsRoot = sys_get_temp_dir().'/flatten-stale-'.uniqid('', true);
        mkdir($jsRoot.'/vue', 0755, true);
        mkdir($jsRoot.'/react', 0755, true);
        file_put_contents($jsRoot.'/app.ts', 'stale vue root file');
        file_put_contents($jsRoot.'/vue/app.ts', 'vue app');
        file_put_contents($jsRoot.'/react/app.tsx', 'react app');

        $installer = new TestableInstaller($this->createStub(IOInterface::class), null);
        $installer->callFlattenFrameworkFiles($jsRoot, 'react');

        $this->assertFileExists($jsRoot.'/app.tsx');
        $this->assertFileDoesNotExist($jsRoot.'/app.ts');
        $this->assertDirectoryDoesNotExist($jsRoot.'/vue');
        $this->assertDirectoryDoesNotExist($jsRoot.'/react');

        (new Filesystem)->remove($jsRoot);
    }

    // -------------------------------------------------------------------------
    // Safety: never change files outside the app's own module copy
    // -------------------------------------------------------------------------

    /** A module's working repo, as a developer has it: history, CI, both stacks. */
    private function makeSourceRepo(): string
    {
        $source = sys_get_temp_dir().'/module-source-'.uniqid('', true);
        foreach (['.git', '.github/workflows', 'resources/js/vue/pages', 'resources/js/react/pages'] as $dir) {
            mkdir($source.'/'.$dir, 0755, true);
        }
        file_put_contents($source.'/.git/HEAD', 'ref: refs/heads/main');
        file_put_contents($source.'/.github/workflows/ci.yml', 'on: push');
        file_put_contents($source.'/resources/js/vue/pages/Index.vue', '<template/>');
        file_put_contents($source.'/resources/js/react/pages/Index.tsx', 'export {}');
        file_put_contents($source.'/composer.json', '{}');

        return $source;
    }

    private function assertSourceUntouched(string $source): void
    {
        $this->assertFileExists($source.'/.git/HEAD');
        $this->assertFileExists($source.'/.github/workflows/ci.yml');
        $this->assertFileExists($source.'/resources/js/vue/pages/Index.vue');
        $this->assertFileExists($source.'/resources/js/react/pages/Index.tsx');
        $this->assertFileDoesNotExist($source.'/resources/js/pages/Index.vue');
    }

    private function makeSafetyInstaller(string $baseDir, array $extra = []): TestableInstaller
    {
        $composer = $this->createStub(Composer::class);
        $root = new RootPackage('root/app', '1.0.0.0', '1.0.0');
        $root->setExtra(['module-dir' => $baseDir] + $extra);
        $composer->method('getPackage')->willReturn($root);

        $installer = new TestableInstaller($this->createStub(IOInterface::class), $composer);
        $installer->setSaucebaseJsonPath($this->writeSaucebaseJson(['framework' => 'vue']));

        return $installer;
    }

    private function pathPackage(string $source, ?bool $symlink = null): Package
    {
        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('path');
        $pkg->setDistUrl($source);
        $pkg->setTransportOptions($symlink === null ? [] : ['symlink' => $symlink]);

        return $pkg;
    }

    public function test_install_leaves_the_source_repo_alone_when_composer_symlinks_it(): void
    {
        // What wiped the module repos: the install-time check ran before Composer created the
        // symlink, then .git, .github and the react/ folder were removed through it.
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/install-symlinked-'.uniqid('', true);
        mkdir($baseDir, 0755, true);

        $installer = $this->makeSafetyInstaller($baseDir, ['module-allow-symlink' => true]);
        $installer->onParentInstall = fn () => symlink($source, $baseDir.'/test-module');

        $repo = $this->createStub(InstalledRepositoryInterface::class);
        $installer->install($repo, $this->pathPackage($source, true));

        $this->assertSourceUntouched($source);

        (new Filesystem)->remove([$baseDir.'/test-module', $baseDir, $source]);
    }

    public function test_removing_excluded_directories_refuses_a_symlinked_module(): void
    {
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/strip-symlinked-'.uniqid('', true);
        mkdir($baseDir, 0755, true);
        symlink($source, $baseDir.'/test-module');

        $installer = $this->makeSafetyInstaller($baseDir);
        $pkg = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $pkg->setDistType('zip');

        try {
            $installer->callRemoveExcludedDirectories($pkg);
            $this->fail('Expected the installer to refuse a symlinked module directory.');
        } catch (ModuleInstallerException $e) {
            $this->assertStringContainsString('test-module', $e->getMessage());
        } finally {
            $this->assertSourceUntouched($source);
            (new Filesystem)->remove([$baseDir.'/test-module', $baseDir, $source]);
        }
    }

    public function test_a_symlinked_path_repository_outside_the_app_is_refused(): void
    {
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/outside-symlink-'.uniqid('', true);
        mkdir($baseDir, 0755, true);

        $installer = $this->makeSafetyInstaller($baseDir);
        $repo = $this->createStub(InstalledRepositoryInterface::class);

        try {
            $installer->install($repo, $this->pathPackage($source));
            $this->fail('Expected a symlinked path repository outside the app to be refused.');
        } catch (ModuleInstallerException $e) {
            $this->assertStringContainsString('"symlink": false', $e->getMessage());
            $this->assertStringContainsString('module-allow-symlink', $e->getMessage());
        } finally {
            $this->assertFalse($installer->parentInstallInvoked);
            (new Filesystem)->remove([$baseDir, $source]);
        }
    }

    public function test_a_copied_path_repository_outside_the_app_is_allowed(): void
    {
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/outside-copy-'.uniqid('', true);
        mkdir($baseDir, 0755, true);

        $installer = $this->makeSafetyInstaller($baseDir);
        $installer->install($this->createStub(InstalledRepositoryInterface::class), $this->pathPackage($source, false));

        $this->assertTrue($installer->parentInstallInvoked);

        (new Filesystem)->remove([$baseDir, $source]);
    }

    public function test_the_symlink_check_can_be_switched_off(): void
    {
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/outside-allowed-'.uniqid('', true);
        mkdir($baseDir, 0755, true);

        $installer = $this->makeSafetyInstaller($baseDir, ['module-allow-symlink' => true]);
        $installer->install($this->createStub(InstalledRepositoryInterface::class), $this->pathPackage($source));

        $this->assertTrue($installer->parentInstallInvoked);

        (new Filesystem)->remove([$baseDir, $source]);
    }

    public function test_update_backs_up_the_module_first_and_keeps_the_last_three(): void
    {
        $baseDir = sys_get_temp_dir().'/update-backup-'.uniqid('', true);
        mkdir($baseDir.'/test-module/.github', 0755, true);
        file_put_contents($baseDir.'/test-module/composer.json', '{"edited": true}');
        file_put_contents($baseDir.'/test-module/.github/ci.yml', 'on: push');

        $backups = $baseDir.'/backups';
        mkdir($backups.'/test-module', 0755, true);
        foreach (['20200101-000000', '20200102-000000', '20200103-000000'] as $old) {
            touch($backups."/test-module/{$old}-1.0.0.tar.gz");
        }

        $installer = $this->makeSafetyInstaller($baseDir);
        $installer->backupRoot = $backups;

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');
        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $installer->update($this->createStub(InstalledRepositoryInterface::class), $initial, $target);

        $archives = glob($backups.'/test-module/*.tar.gz');
        sort($archives);
        $this->assertCount(3, $archives);
        $this->assertStringNotContainsString('20200101', implode(' ', $archives));

        $newest = end($archives);
        $listing = (new Process(['tar', '-tzf', $newest]))->mustRun()->getOutput();
        $this->assertStringContainsString('test-module/composer.json', $listing);
        $this->assertStringContainsString('test-module/.github/ci.yml', $listing);

        (new Filesystem)->remove($baseDir);
    }

    public function test_backups_can_be_switched_off(): void
    {
        $baseDir = sys_get_temp_dir().'/update-no-backup-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/composer.json', '{}');

        $installer = $this->makeSafetyInstaller($baseDir, ['module-backups' => 0]);
        $installer->backupRoot = $baseDir.'/backups';

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');
        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $installer->update($this->createStub(InstalledRepositoryInterface::class), $initial, $target);

        $this->assertDirectoryDoesNotExist($baseDir.'/backups');

        (new Filesystem)->remove($baseDir);
    }

    public function test_a_copied_path_repository_is_made_the_apps_own_copy(): void
    {
        // symlink: false mirrors the whole folder, .git included; that copy is the app's.
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/install-copied-'.uniqid('', true);
        mkdir($baseDir, 0755, true);

        $installer = $this->makeSafetyInstaller($baseDir);
        $installer->onParentInstall = fn () => (new Filesystem)->mirror($source, $baseDir.'/test-module');
        $installer->install($this->createStub(InstalledRepositoryInterface::class), $this->pathPackage($source, false));

        $this->assertDirectoryDoesNotExist($baseDir.'/test-module/.git');
        $this->assertFileExists($baseDir.'/test-module/resources/js/pages/Index.vue');
        $this->assertDirectoryDoesNotExist($baseDir.'/test-module/resources/js/react');
        $this->assertSourceUntouched($source);

        (new Filesystem)->remove([$baseDir, $source]);
    }

    public function test_a_worktree_checkout_is_never_changed(): void
    {
        // Worktrees and submodules have a .git file pointing at the real git dir, not a folder.
        $baseDir = sys_get_temp_dir().'/update-worktree-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/.git', 'gitdir: /elsewhere/.git/worktrees/test-module');
        file_put_contents($baseDir.'/test-module/composer.json', '{"edited": true}');

        $installer = $this->makeSafetyInstaller($baseDir);
        $installer->backupRoot = $baseDir.'/backups';

        $initial = new Package('saucebase/test-module', '1.0.0.0', '1.0.0');
        $initial->setDistType('zip');
        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $installer->update($this->createStub(InstalledRepositoryInterface::class), $initial, $target);

        $this->assertFileExists($baseDir.'/test-module/.git');
        $this->assertStringContainsString('edited', (string) file_get_contents($baseDir.'/test-module/composer.json'));
        $this->assertFalse($installer->downloadBaseInvoked);

        (new Filesystem)->remove($baseDir);
    }

    public function test_a_branch_version_backs_up_as_one_file(): void
    {
        $baseDir = sys_get_temp_dir().'/backup-branch-'.uniqid('', true);
        mkdir($baseDir.'/test-module', 0755, true);
        file_put_contents($baseDir.'/test-module/composer.json', '{}');

        $installer = $this->makeSafetyInstaller($baseDir);
        $installer->backupRoot = $baseDir.'/backups';

        $initial = new Package('saucebase/test-module', 'dev-feature/foo', 'dev-feature/foo');
        $initial->setDistType('zip');
        $target = new Package('saucebase/test-module', '2.0.0.0', '2.0.0');
        $target->setDistType('zip');

        $installer->update($this->createStub(InstalledRepositoryInterface::class), $initial, $target);

        $archives = glob($baseDir.'/backups/test-module/*.tar.gz');
        $this->assertCount(1, $archives);
        $this->assertStringContainsString('dev-feature-foo', basename($archives[0]));

        (new Filesystem)->remove($baseDir);
    }

    public function test_composer_mirror_path_repos_counts_as_a_copy(): void
    {
        $source = $this->makeSourceRepo();
        $baseDir = sys_get_temp_dir().'/outside-env-mirror-'.uniqid('', true);
        mkdir($baseDir, 0755, true);
        putenv('COMPOSER_MIRROR_PATH_REPOS=1');

        try {
            $installer = $this->makeSafetyInstaller($baseDir);
            $installer->install($this->createStub(InstalledRepositoryInterface::class), $this->pathPackage($source));
            $this->assertTrue($installer->parentInstallInvoked);

            // An explicit symlink: true still wins over the environment, as in Composer.
            $this->expectException(ModuleInstallerException::class);
            $this->makeSafetyInstaller($baseDir)->install($this->createStub(InstalledRepositoryInterface::class), $this->pathPackage($source, true));
        } finally {
            putenv('COMPOSER_MIRROR_PATH_REPOS');
            (new Filesystem)->remove([$baseDir, $source]);
        }
    }
}
