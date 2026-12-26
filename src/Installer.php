<?php

namespace Saucebase\ModuleInstaller;

use Composer\Installer\LibraryInstaller;
use Composer\IO\IOInterface;
use Composer\Package\AliasPackage;
use Composer\Package\PackageInterface;
use Composer\PartialComposer;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Semver\Constraint\Constraint;
use Composer\Util\Filesystem;
use React\Promise\PromiseInterface;
use Saucebase\ModuleInstaller\Exceptions\ModuleInstallerException;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * @property PartialComposer $composer
 * @property IOInterface $io
 */
class Installer extends LibraryInstaller
{
    const DEFAULT_ROOT = 'modules';

    /** Saucebase's own modules, app starting points built from them, and the modules an application writes. */
    const DEFAULT_MODULE_TYPES = ['saucebase-module', 'saucebase-template', 'laravel-module'];

    const DEFAULT_EXCLUDED_DIRS = ['.github', '.git'];

    const DEFAULT_UPDATE_STRATEGY = 'merge';

    const KNOWN_FRAMEWORKS = ['vue', 'react'];

    const UPDATE_STRATEGY_MERGE = 'merge';

    const UPDATE_STRATEGY_OVERWRITE = 'overwrite';

    /** Backups kept per module before an update or removal changes its folder. */
    const DEFAULT_BACKUPS = 3;

    public function getInstallPath(PackageInterface $package)
    {
        return $this->getBaseInstallationPath().'/'.$this->getModuleName($package);
    }

    /**
     * Get the base path that the module should be installed into.
     * Defaults to Modules/ and can be overridden in the module's composer.json.
     *
     * @return string
     */
    protected function getBaseInstallationPath()
    {
        if (! $this->composer || ! $this->composer->getPackage()) {
            return self::DEFAULT_ROOT;
        }

        $extra = $this->composer->getPackage()->getExtra();

        if (! $extra || empty($extra['module-dir'])) {
            return self::DEFAULT_ROOT;
        }

        return $extra['module-dir'];
    }

    /**
     * Get the module directory name from the package name.
     * "saucebase/something-nice" → "something-nice" (lowercase slug, hyphens preserved).
     *
     * @param  PackageInterface  $package  Composer Package Interface
     * @return string Module directory name
     *
     * @throws ModuleInstallerException
     */
    protected function getModuleName(PackageInterface $package)
    {
        $name = $package->getPrettyName(); // e.g. "saucebase/something-nice"

        if (strpos($name, '/') === false) {
            throw new ModuleInstallerException("Invalid package name: $name");
        }

        // Take only the part after the vendor (index 1) and lowercase it
        [, $packageName] = explode('/', $name, 2);

        return strtolower($packageName);
    }

    public function supports($packageType)
    {
        return in_array($packageType, $this->getSupportedModuleTypes(), true);
    }

    /**
     * @return list<string>
     */
    protected function getSupportedModuleTypes(): array
    {
        if (! $this->composer || ! $this->composer->getPackage()) {
            return self::DEFAULT_MODULE_TYPES;
        }

        $extra = $this->composer->getPackage()->getExtra();

        if (! $extra || empty($extra['module-type'])) {
            return self::DEFAULT_MODULE_TYPES;
        }

        return [$extra['module-type']];
    }

    /**
     * Get the list of directories to exclude during installation.
     * Can be configured via the 'module-exclude-dirs' key in composer.json extra.
     *
     * @return array
     */
    protected function getExcludedDirectories()
    {
        if (! $this->composer || ! $this->composer->getPackage()) {
            return self::DEFAULT_EXCLUDED_DIRS;
        }

        $extra = $this->composer->getPackage()->getExtra();

        if (! $extra || empty($extra['module-exclude-dirs'])) {
            return self::DEFAULT_EXCLUDED_DIRS;
        }

        return $extra['module-exclude-dirs'];
    }

    /**
     * Remove excluded directories after package installation.
     *
     * @return void
     */
    protected function removeExcludedDirectories(PackageInterface $package)
    {
        $installPath = $this->getInstallPath($package);
        $excludedDirs = $this->getExcludedDirectories();

        if (empty($excludedDirs)) {
            return;
        }

        $this->assertOwnCopy($installPath, placedByComposer: true);

        $filesystem = new Filesystem;

        foreach ($excludedDirs as $dir) {
            $dirPath = $installPath.'/'.$dir;
            if (is_dir($dirPath)) {
                $filesystem->removeDirectory($dirPath);
                $this->io->write("  - Excluded directory: <info>$dir</info>");
            }
        }
    }

    /**
     * Get the update strategy to use when updating a module.
     * Defaults to 'merge' and can be overridden via extra['module-update-strategy'].
     */
    protected function getUpdateStrategy(): string
    {
        if (! $this->composer || ! $this->composer->getPackage()) {
            return self::DEFAULT_UPDATE_STRATEGY;
        }

        $extra = $this->composer->getPackage()->getExtra();

        if (! $extra || empty($extra['module-update-strategy'])) {
            return self::DEFAULT_UPDATE_STRATEGY;
        }

        $strategy = $extra['module-update-strategy'];
        $allowed = [self::UPDATE_STRATEGY_MERGE, self::UPDATE_STRATEGY_OVERWRITE];

        if (! in_array($strategy, $allowed, true)) {
            $this->io->writeError(
                sprintf(
                    '  <warning>Invalid module-update-strategy "%s". Falling back to "%s".</warning>',
                    $strategy,
                    self::DEFAULT_UPDATE_STRATEGY
                )
            );

            return self::DEFAULT_UPDATE_STRATEGY;
        }

        return $strategy;
    }

    /**
     * Restore a stashed module directory back to its original install path.
     * If the original path was re-created (e.g. by a partial update), the stash is discarded.
     */
    protected function restoreStash(string $stashPath, PackageInterface $package): void
    {
        $originalPath = $this->getInstallPath($package);
        if (! is_dir($originalPath)) {
            (new SymfonyFilesystem)->rename($stashPath, $originalPath);
        } else {
            (new Filesystem)->removeDirectory($stashPath);
        }
    }

    /**
     * Rename the module directory to a temp location and return the temp path.
     * Returns null if the directory does not exist.
     */
    protected function stashModuleDir(string $path): ?string
    {
        if (! is_dir($path)) {
            return null;
        }

        $stash = sys_get_temp_dir().'/module-stash-'.uniqid('', true);
        (new SymfonyFilesystem)->rename($path, $stash);

        return $stash;
    }

    /**
     * Download the given package version into $basePath using Composer's DownloadManager
     * so the dist cache is reused. Returns a promise that resolves when ready.
     */
    protected function downloadBase(PackageInterface $initial, string $basePath): PromiseInterface
    {
        $dm = $this->composer->getDownloadManager();

        return $dm->download($initial, $basePath)
            ->then(fn () => $dm->install($initial, $basePath));
    }

    /**
     * The package to download as the original of the installed version, or null when there is none.
     * A module locked as the app's own `modules/*` folder is no original: it has the app's changes.
     * The published package of the same version is, except for a branch, which may have moved on.
     */
    private function findMergeBase(PackageInterface $initial): ?PackageInterface
    {
        if ($initial->getDistType() !== 'path') {
            return $initial;
        }

        if ($initial->isDev()) {
            return null;
        }

        $published = $this->composer->getRepositoryManager()
            ->findPackages($initial->getName(), new Constraint('==', $initial->getVersion()));

        foreach ($published as $package) {
            if (! $package instanceof AliasPackage && $package->getDistType() !== 'path') {
                return $package;
            }
        }

        return null;
    }

    /**
     * 3-way merge stash (user's copy) against base (original version) into install (new version).
     *
     * Decision table:
     *   stash + base + install  → git merge-file (3-way merge); a binary file both sides
     *                             changed stays the user's, with upstream's saved next to it
     *   stash + base, no install → upstream deleted the file — leave it gone
     *   stash only (no base)    → user-added file — copy to install
     *   install only            → upstream-added file — already there, no action needed
     */
    protected function mergeStash(string $stash, string $base, string $install): void
    {
        $finder = (new Finder)->files()->in($stash);

        foreach ($finder as $file) {
            $rel = $file->getRelativePathname();
            $stashFile = $stash.'/'.$rel;
            $baseFile = $base.'/'.$rel;
            $newFile = $install.'/'.$rel;

            if (! file_exists($baseFile)) {
                // User-added file (not in original dist) — always keep
                (new SymfonyFilesystem)->copy($stashFile, $newFile, true);

                continue;
            }

            if (! is_file($newFile)) {
                // Upstream deleted this file, or put a directory in its place — respect that, do not restore
                continue;
            }

            // One side unchanged: take the other, no merge. `git merge-file` refuses binary
            // files (an image) with a non-zero exit even then, which read as a conflict.
            $yours = (string) file_get_contents($stashFile);
            $upstream = (string) file_get_contents($newFile);
            if ($yours === $upstream || $yours === file_get_contents($baseFile)) {
                continue; // $newFile already holds the result
            }
            if ($upstream === file_get_contents($baseFile)) {
                (new SymfonyFilesystem)->copy($stashFile, $newFile, true);

                continue;
            }

            // Both sides changed a binary file: there is nothing to merge and no conflict to stage.
            // Checked here because git only looks for a NUL byte in the first 8000 bytes.
            if (str_contains($yours.$upstream.file_get_contents($baseFile), "\0")) {
                $saved = $this->saveUpstreamCopy($upstream, $stash, $install, $rel);
                // Moved into place from the same folder: copy(), or a move from another disk, would write
                // through a symlink, and a failed copy leaves $newFile whole.
                $yoursCopy = $newFile.'.merge-work';
                (new SymfonyFilesystem)->copy($stashFile, $yoursCopy, true);
                (new SymfonyFilesystem)->rename($yoursCopy, $newFile, true);
                $this->io->writeError("  <warning>You and the new version both changed $rel — kept yours, saved the new version as $saved</warning>");

                continue;
            }

            // Both sides changed it — 3-way merge
            $merged = $stashFile.'.merge-work';
            copy($stashFile, $merged);

            $process = new Process(
                ['git', 'merge-file', '-L', 'yours', '-L', 'original', '-L', 'upstream',
                    $merged, $baseFile, $newFile]
            );
            $process->run();

            // exit code >0 = conflict markers inserted, but result is still usable
            if ($process->getExitCode() > 0) {
                $this->io->writeError("  <warning>Merge conflict in $rel — conflict markers inserted</warning>");
                // $newFile is still the clean upstream copy here — rename happens at line below.
                $this->stageConflictInIndex($stashFile, $baseFile, $newFile, $install, $rel);
            }

            (new SymfonyFilesystem)->rename($merged, $newFile, true);
        }
    }

    /**
     * Saves upstream's version of a file next to it as `<file>.upstream` and returns that path.
     * A different file already using the name, in the user's copy or in the new version, is
     * never overwritten: the copy becomes `<file>.upstream-2`, and so on.
     */
    private function saveUpstreamCopy(string $upstream, string $stash, string $install, string $rel): string
    {
        $isTaken = fn (string $path) => is_link($path)
            || (file_exists($path) && (! is_file($path) || file_get_contents($path) !== $upstream));

        $saved = $rel.'.upstream';
        for ($n = 2; $isTaken($stash.'/'.$saved) || $isTaken($install.'/'.$saved); $n++) {
            $saved = $rel.'.upstream-'.$n;
        }

        (new SymfonyFilesystem)->dumpFile($install.'/'.$saved, $upstream);

        return $saved;
    }

    /**
     * Register the three pre-merge file versions in git's index at stages 1/2/3 so the
     * working-tree file (with conflict markers) appears as a real conflict in `git status`,
     * VSCode's Source Control panel, and the merge editor.
     *
     * Fails silently — if git is unavailable or $installPath is outside a repo, the conflict
     * markers remain in the file but the index is left unchanged.
     */
    protected function stageConflictInIndex(
        string $ours,
        string $base,
        string $theirs,
        string $installPath,
        string $relativePathname
    ): void {
        try {
            $gitRootProc = new Process(['git', '-C', $installPath, 'rev-parse', '--show-toplevel']);
            $gitRootProc->run();
            if (! $gitRootProc->isSuccessful()) {
                return;
            }
            $root = rtrim($gitRootProc->getOutput(), "\r\n");

            $absFile = $installPath.DIRECTORY_SEPARATOR.$relativePathname;
            $absFile = str_replace('\\', '/', realpath($absFile) ?: $absFile);
            $rootNorm = rtrim(str_replace('\\', '/', $root), '/');
            if (strpos($absFile, $rootNorm.'/') !== 0) {
                return;
            }
            $relFromRoot = substr($absFile, strlen($rootNorm) + 1);

            $hashBase = new Process(['git', '-C', $root, 'hash-object', '-w', $base]);
            $hashOurs = new Process(['git', '-C', $root, 'hash-object', '-w', $ours]);
            $hashTheirs = new Process(['git', '-C', $root, 'hash-object', '-w', $theirs]);
            $hashBase->run();
            $hashOurs->run();
            $hashTheirs->run();

            if (! $hashBase->isSuccessful() || ! $hashOurs->isSuccessful() || ! $hashTheirs->isSuccessful()) {
                return;
            }

            $shaBase = trim($hashBase->getOutput());
            $shaOurs = trim($hashOurs->getOutput());
            $shaTheirs = trim($hashTheirs->getOutput());

            foreach ([$shaBase, $shaOurs, $shaTheirs] as $sha) {
                if (! preg_match('/^[0-9a-f]{40}$/', $sha)) {
                    return;
                }
            }

            // --force-remove is required because the working-tree file already exists
            // (written by downloadFresh); plain --remove is a no-op when the file is present.
            $remove = new Process(['git', '-C', $root, 'update-index', '--force-remove', $relFromRoot]);
            $remove->run();
            if (! $remove->isSuccessful()) {
                return;
            }

            $indexInfo = implode("\n", [
                "100644 {$shaBase} 1\t{$relFromRoot}",
                "100644 {$shaOurs} 2\t{$relFromRoot}",
                "100644 {$shaTheirs} 3\t{$relFromRoot}",
            ])."\n";

            $updateIndex = new Process(['git', '-C', $root, 'update-index', '--index-info']);
            $updateIndex->setInput($indexInfo);
            $updateIndex->run();
        } catch (\Throwable $e) {
            // Degrade gracefully — conflict markers remain in the file.
        }
    }

    /**
     * Returns true when the package is served by a local path repository.
     * Path repos have source == install path, so the normal download/delete cycle would
     * wipe the user's files before trying to copy from the now-missing source.
     */
    protected function isPathRepository(PackageInterface $package): bool
    {
        if ($package->getDistType() !== 'path') {
            return false;
        }

        return $this->isLocallyTracked($this->getInstallPath($package));
    }

    /**
     * Returns true when the install path is a locally-managed directory that should never
     * be overwritten by the installer — either an OS symlink (path repo with symlink:true)
     * or a git-tracked dev clone (.git present).
     *
     * Packagist-installed modules have .git removed by DEFAULT_EXCLUDED_DIRS, so they never
     * match this check and remain updateable from Packagist.
     */
    protected function isLocallyTracked(string $path): bool
    {
        // A worktree or submodule has a .git file pointing at its git dir, not a folder.
        return is_link($path) || file_exists($path.'/.git');
    }

    /**
     * Returns true when the install path already holds module files. An existing but empty
     * directory does not count — that is a leftover, not an installed module.
     */
    protected function hasModuleFiles(string $path): bool
    {
        return is_dir($path) && (new \FilesystemIterator($path))->valid();
    }

    /**
     * Returns true when a package has dist.type=path but its install path is NOT locally
     * tracked (no symlink, no .git). This identifies a Packagist-installed module that was
     * re-resolved by the modules/* path repository on a subsequent composer update.
     * The files are already in place; no download should occur.
     */
    protected function isInstalledModuleResolvedAsPath(PackageInterface $package): bool
    {
        return $package->getDistType() === 'path'
            && ! $this->isLocallyTracked($this->getInstallPath($package));
    }

    /**
     * Returns the package to register in installed.json after a path-skip scenario.
     * When initial has non-path dist info (Packagist zip/tar), returns a clone of target
     * with initial's dist metadata copied over so the lock file retains the Packagist
     * source rather than recording dist.type=path.
     * When initial is also path (already-polluted lock), returns target unchanged.
     */
    protected function resolveRegistrationTarget(
        PackageInterface $initial,
        PackageInterface $target
    ): PackageInterface {
        if ($initial->getDistType() !== null && $initial->getDistType() !== 'path') {
            $clone = clone $target;
            $clone->setDistType($initial->getDistType());
            $clone->setDistUrl($initial->getDistUrl());
            $clone->setDistReference($initial->getDistReference());
            $clone->setDistSha1Checksum($initial->getDistSha1Checksum());

            return $clone;
        }

        return $target;
    }

    /**
     * Returns the path to saucebase.json. Extracted for testability.
     */
    protected function getSaucebaseJsonPath(): string
    {
        return getcwd().'/saucebase.json';
    }

    /** @return array<mixed> Empty when the file is missing or not valid JSON. */
    private function readSaucebaseJson(): array
    {
        $path = $this->getSaucebaseJsonPath();
        $data = file_exists($path) ? json_decode(file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * Folder names in modules/ whose updates are off: `skip-updates` in saucebase.json.
     *
     * @return list<string>
     *
     * @throws ModuleInstallerException When the file can't be read: updating anyway could update a listed module.
     */
    public function getSkippedModules(): array
    {
        $path = $this->getSaucebaseJsonPath();

        if (file_exists($path) && ! json_validate((string) file_get_contents($path))) {
            throw new ModuleInstallerException('saucebase.json is not valid JSON, so the modules whose updates are off are unknown. Fix it, then update again.');
        }

        return array_values(array_filter((array) ($this->readSaucebaseJson()['skip-updates'] ?? []), is_string(...)));
    }

    /**
     * Reads the selected framework from saucebase.json.
     * Returns null when: file missing, invalid JSON, contributor checkout, framework not set, or invalid name.
     */
    protected function getSelectedFramework(): ?string
    {
        $data = $this->readSaucebaseJson();

        if ($data['contributor'] ?? false) {
            return null;
        }

        $framework = $data['framework'] ?? null;

        if (! is_string($framework) || ! in_array($framework, self::KNOWN_FRAMEWORKS, true)) {
            return null;
        }

        return $framework;
    }

    /**
     * Copies the selected framework's JS files flat into resources/js/ and removes all framework subdirs.
     * Silent-skips when: no resources/js dir (PHP-only module) or no framework selected.
     * Hard-fails when resources/js exists but the selected framework subdir is missing.
     */
    protected function copyFrameworkFiles(PackageInterface $package): void
    {
        $jsRoot = $this->getInstallPath($package).'/resources/js';

        if (! is_dir($jsRoot)) {
            return;
        }

        $this->assertOwnCopy($this->getInstallPath($package), placedByComposer: true);

        $framework = $this->getSelectedFramework();

        if (! $framework) {
            return;
        }

        $fwPath = $jsRoot.'/'.$framework;

        if (! is_dir($fwPath)) {
            throw new \RuntimeException(sprintf(
                '%s does not support %s. Check the module\'s documentation for framework support.',
                $package->getName(),
                $framework
            ));
        }

        $this->flattenFrameworkFiles($jsRoot, $framework);
        $this->rewriteCrossModuleImports($jsRoot);
    }

    /**
     * Strips any framework subdirectory segment from cross-module import paths in JS/TS/Vue files.
     * After flattening, imports like @modules/billing/resources/js/vue/Foo.vue become
     *
     * @modules/billing/resources/js/Foo.vue regardless of which framework is active.
     */
    protected function rewriteCrossModuleImports(string $jsRoot): void
    {
        $extensions = ['vue', 'ts', 'tsx', 'js'];
        $fwPattern = implode('|', array_map('preg_quote', self::KNOWN_FRAMEWORKS));

        foreach ((new Finder)->files()->in($jsRoot) as $file) {
            if (! in_array($file->getExtension(), $extensions, true)) {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            $rewritten = preg_replace(
                "#(@modules/[^/]+/resources/js/)({$fwPattern})/#",
                '$1',
                $content
            );

            if ($rewritten !== $content) {
                file_put_contents($file->getPathname(), $rewritten);
            }
        }
    }

    /**
     * Copies files from $jsRoot/$framework flat into $jsRoot, then removes all known framework subdirs.
     * Extracted so the same flattening can be applied to any path (e.g. the merge-base temp dir).
     */
    protected function flattenFrameworkFiles(string $jsRoot, string $framework): void
    {
        $targetPaths = [];
        if (is_dir($jsRoot.'/'.$framework)) {
            foreach ((new Finder)->files()->in($jsRoot.'/'.$framework) as $f) {
                $targetPaths[$f->getRelativePathname()] = true;
            }
        }

        $stale = [];
        foreach (self::KNOWN_FRAMEWORKS as $fw) {
            if ($fw === $framework || ! is_dir($jsRoot.'/'.$fw)) {
                continue;
            }
            foreach ((new Finder)->files()->in($jsRoot.'/'.$fw) as $f) {
                $rel = $f->getRelativePathname();
                if (! isset($targetPaths[$rel])) {
                    $stale[] = $rel;
                }
            }
        }

        $this->copyDirectory($jsRoot.'/'.$framework, $jsRoot);
        $this->shortenImportsLeavingTheFrameworkFolder($jsRoot, array_keys($targetPaths));

        $fs = new Filesystem;
        foreach (self::KNOWN_FRAMEWORKS as $fw) {
            $fs->removeDirectory($jsRoot.'/'.$fw);
        }

        $sfFs = new SymfonyFilesystem;
        foreach ($stale as $rel) {
            if (file_exists($jsRoot.'/'.$rel)) {
                $sfFs->remove($jsRoot.'/'.$rel);
            }
        }
    }

    /**
     * A flattened file sits one folder higher than it did, so a relative import that
     * reached outside its framework folder (shared `lib/`, `types`) is one `../` too long.
     * Imports that stayed inside the folder moved along with the file and stay as they are.
     *
     * @param  list<string>  $files  Paths relative to $jsRoot, as they were inside the framework folder.
     */
    private function shortenImportsLeavingTheFrameworkFolder(string $jsRoot, array $files): void
    {
        foreach ($files as $relative) {
            if (! in_array(pathinfo($relative, PATHINFO_EXTENSION), ['vue', 'ts', 'tsx', 'js'], true)) {
                continue;
            }

            $depth = substr_count(str_replace('\\', '/', $relative), '/');
            $path = $jsRoot.'/'.$relative;
            $content = file_get_contents($path);

            $rewritten = preg_replace_callback(
                '#((?:from|import|require)\s*\(?\s*[\'"])((?:\.\./)+)#',
                function (array $match) use ($depth) {
                    $levels = substr_count($match[2], '../');

                    if ($levels <= $depth) {
                        return $match[0];
                    }

                    return $match[1].($levels === 1 ? './' : str_repeat('../', $levels - 1));
                },
                $content
            );

            if ($rewritten !== $content) {
                file_put_contents($path, $rewritten);
            }
        }
    }

    /**
     * Recursively copies all files from $source into $dest, preserving relative paths.
     */
    private function copyDirectory(string $source, string $dest): void
    {
        $fs = new SymfonyFilesystem;
        $finder = (new Finder)->files()->in($source);

        foreach ($finder as $file) {
            $fs->copy($file->getPathname(), $dest.'/'.$file->getRelativePathname(), true);
        }
    }

    /**
     * Proxy for parent::install() — extracted for testability.
     */
    protected function parentInstall(InstalledRepositoryInterface $repo, PackageInterface $package): PromiseInterface
    {
        return parent::install($repo, $package);
    }

    /**
     * Override install to remove excluded directories and deploy framework files after installation.
     * Skips entirely for path repositories — their files are already in place.
     *
     * {@inheritDoc}
     */
    public function install(InstalledRepositoryInterface $repo, PackageInterface $package): ?PromiseInterface
    {
        $this->refuseSymlinkedSourceOutsideApp($package);

        if ($this->isPathRepository($package)) {
            $this->io->write("  - <info>Skipping install for path repository:</info> {$package->getPrettyName()}");

            if (! $repo->hasPackage($package)) {
                $repo->addPackage(clone $package);
            }

            return \React\Promise\resolve(null);
        }

        if ($this->isLocallyTracked($this->getInstallPath($package))) {
            $this->io->write("  - <info>Skipping install for locally tracked module:</info> {$package->getPrettyName()}");

            if (! $repo->hasPackage($package)) {
                $repo->addPackage(clone $package);
            }

            return \React\Promise\resolve(null);
        }

        // Module files are already on disk — copy-and-own means the working tree wins.
        // Covers a repeat run re-resolved by the modules/* path repo, and a production deploy
        // where modules/ is committed to the app repo but vendor/ is empty, so Composer treats
        // every module as a fresh install and the download would clobber the user's edits.
        // Version bumps still land: those are update() operations, which merge.
        if ($this->hasModuleFiles($this->getInstallPath($package))) {
            $this->io->write("  - <info>Skipping install (module files already present):</info> {$package->getPrettyName()}");

            if (! $repo->hasPackage($package)) {
                $repo->addPackage(clone $package);
            }

            return \React\Promise\resolve(null);
        }

        $promise = $this->parentInstall($repo, $package);

        return $promise->then(function () use ($package) {
            // Checked again now that Composer has placed the files: a path repository is a
            // symlink only from this point, and stripping through it would edit the source.
            if (is_link($this->getInstallPath($package))) {
                $this->io->write("  - <info>Skipping copy-and-own for linked module:</info> {$package->getPrettyName()}");

                return;
            }

            $this->removeExcludedDirectories($package);
            $this->copyFrameworkFiles($package);
        });
    }

    /**
     * Download a specific package version to the given path using Composer's DownloadManager.
     * Used for both base (original) and target (new) version fetches during update.
     */
    protected function downloadFresh(PackageInterface $package, string $path): PromiseInterface
    {
        $dm = $this->composer->getDownloadManager();

        return $dm->download($package, $path)
            ->then(fn () => $dm->install($package, $path));
    }

    /**
     * Override update to preserve user customisations (merge strategy) or replace entirely (overwrite).
     * Skips entirely for path repositories — their files are managed by git/the path repo mechanism.
     *
     * Does NOT call parent::update() because that uses GitDownloader::update() which requires a .git
     * directory. Since we remove .git after initial install (copy-and-own model), we instead do a
     * fresh download of the target version directly to the install path.
     *
     * {@inheritDoc}
     */
    public function update(InstalledRepositoryInterface $repo, PackageInterface $initial, PackageInterface $target): ?PromiseInterface
    {
        $this->refuseSymlinkedSourceOutsideApp($target);

        if ($this->isPathRepository($target)) {
            $this->io->write("  - <info>Skipping update for path repository:</info> {$target->getPrettyName()}");

            if ($repo->hasPackage($initial)) {
                $repo->removePackage($initial);
            }

            if (! $repo->hasPackage($target)) {
                $repo->addPackage(clone $target);
            }

            return \React\Promise\resolve(null);
        }

        $installPath = $this->getInstallPath($target);

        if ($this->isLocallyTracked($installPath)) {
            $this->io->write("  - <info>Skipping update for locally tracked module:</info> {$target->getPrettyName()}");

            if ($repo->hasPackage($initial)) {
                $repo->removePackage($initial);
            }

            if (! $repo->hasPackage($target)) {
                $repo->addPackage(clone $target);
            }

            return \React\Promise\resolve(null);
        }

        // Target was re-resolved by modules/* path repo (not a dev repo).
        // Files are already in place at the same version — skip download, update tracking only.
        // Copies initial's dist info onto the registered clone so the lock records zip/tar
        // rather than dist.type=path, preventing future composer install failures on fresh clones.
        if ($this->isInstalledModuleResolvedAsPath($target)) {
            $this->io->write("  - <info>Skipping download (module resolved as path by modules/* repo):</info> {$target->getPrettyName()}");
            $registrationTarget = $this->resolveRegistrationTarget($initial, $target);
            $this->binaryInstaller->removeBinaries($initial);
            $this->binaryInstaller->installBinaries($registrationTarget, $installPath);
            if ($repo->hasPackage($initial)) {
                $repo->removePackage($initial);
            }
            if (! $repo->hasPackage($registrationTarget)) {
                $repo->addPackage(clone $registrationTarget);
            }

            return \React\Promise\resolve(null);
        }

        $this->assertOwnCopy($installPath);
        $this->backupModule($installPath, $initial);

        $stashPath = null;
        $basePath = null;
        $merge = $this->getUpdateStrategy() === self::UPDATE_STRATEGY_MERGE;
        $base = $merge ? $this->findMergeBase($initial) : null;

        if ($merge && $base === null) {
            $this->io->writeError("  <warning>Your changes to {$initial->getPrettyName()} could not be merged: {$initial->getPrettyVersion()} is not published, so there is no original to compare with. The new version replaces the folder.</warning>");
        }

        if ($base !== null) {
            $stashPath = $this->stashModuleDir($this->getInstallPath($initial));
            if ($stashPath !== null) {
                $basePath = sys_get_temp_dir().'/module-base-'.uniqid('', true);
            }
        } else {
            // Overwrite: stash for rollback safety rather than deleting outright.
            // $basePath stays null, which signals overwrite mode in the callbacks.
            // Also covers a merge without a base: there is nothing to compare the app's copy with.
            $stashPath = $this->stashModuleDir($installPath);
        }

        // Inside then(), so a download that throws at once also reaches the rollback below.
        return \React\Promise\resolve(null)
            ->then(fn () => $basePath !== null ? $this->downloadBase($base, $basePath) : null)
            ->then(fn () => $this->downloadFresh($target, $installPath))
            ->then(
                function () use ($repo, $initial, $target, $installPath, $stashPath, $basePath) {
                    $this->removeExcludedDirectories($target);
                    $this->copyFrameworkFiles($target);
                    if ($basePath !== null) {
                        // Merge strategy: flatten the base so all 3 sides share the same file layout.
                        // Without this, mergeStash() would compare flattened stash files (e.g. app.ts)
                        // against unflattened base files (e.g. vue/app.ts), misclassifying every file
                        // as user-added and silently discarding all upstream changes.
                        $framework = $this->getSelectedFramework();
                        $baseJsRoot = $basePath.'/resources/js';
                        if ($framework && is_dir($baseJsRoot.'/'.$framework)) {
                            $this->flattenFrameworkFiles($baseJsRoot, $framework);
                        }
                        // Apply 3-way merge then clean up base temp dir
                        $this->mergeStash($stashPath, $basePath, $installPath);
                        (new Filesystem)->removeDirectory($basePath);
                    }
                    if ($stashPath !== null) {
                        // Both strategies: download succeeded — discard the stash
                        (new Filesystem)->removeDirectory($stashPath);
                    }

                    // Direct repo tracking — equivalent to parent::update() minus the download.
                    $this->binaryInstaller->removeBinaries($initial);
                    $this->binaryInstaller->installBinaries($target, $installPath);
                    if ($repo->hasPackage($initial)) {
                        $repo->removePackage($initial);
                    }
                    if (! $repo->hasPackage($target)) {
                        $repo->addPackage(clone $target);
                    }

                    return \React\Promise\resolve(null);
                },
                function (\Throwable $e) use ($stashPath, $basePath, $initial) {
                    if ($stashPath !== null) {
                        $this->restoreStash($stashPath, $initial);
                    }
                    if ($basePath !== null) {
                        (new Filesystem)->removeDirectory($basePath);
                    }
                    throw $e;
                }
            );
    }

    /**
     * Whether to delete the module directory on uninstall.
     * Defaults to true while backups are on (the folder is backed up first). With
     * extra['module-backups'] = 0 it stays unless extra['module-delete-on-remove'] is true.
     */
    protected function shouldDeleteOnRemove(): bool
    {
        if (! $this->composer || ! $this->composer->getPackage()) {
            return false;
        }

        $extra = $this->composer->getPackage()->getExtra();

        // The folder is backed up before it goes, so deleting is safe by default; with
        // backups off it stays unless the app asks for deletion.
        return (bool) ($extra['module-delete-on-remove'] ?? (int) ($extra['module-backups'] ?? self::DEFAULT_BACKUPS) > 0);
    }

    /**
     * Override uninstall to protect path repository files from deletion.
     * A `composer remove` on a path repo must never wipe the working source directory.
     * Other module directories are deleted when shouldDeleteOnRemove() says so (after a
     * backup while backups are on) and no other installed package shares the folder.
     *
     * {@inheritDoc}
     */
    public function uninstall(InstalledRepositoryInterface $repo, PackageInterface $package): ?PromiseInterface
    {
        if ($this->isPathRepository($package)) {
            $this->io->write("  - <info>Skipping uninstall for path repository:</info> {$package->getPrettyName()}");

            if ($repo->hasPackage($package)) {
                $repo->removePackage($package);
            }

            return \React\Promise\resolve(null);
        }

        if (! $this->shouldDeleteOnRemove()) {
            $installPath = $this->getInstallPath($package);
            $this->io->write("  - <info>Keeping the module directory (module-delete-on-remove is off); delete it to finish removing the module:</info> {$installPath}");

            if ($repo->hasPackage($package)) {
                $repo->removePackage($package);
            }

            return \React\Promise\resolve(null);
        }

        $sharedWith = $this->packageSharingFolder($repo, $package);
        if ($sharedWith !== null) {
            $this->io->write("  - <info>Keeping the module directory, {$sharedWith} still uses it:</info> {$this->getInstallPath($package)}");
            $repo->removePackage($package);

            return \React\Promise\resolve(null);
        }

        $this->assertOwnCopy($this->getInstallPath($package));
        $this->backupModule($this->getInstallPath($package), $package);

        return parent::uninstall($repo, $package);
    }

    /** Another installed module in this folder: modules of one name share it, whatever their vendor. */
    protected function packageSharingFolder(InstalledRepositoryInterface $repo, PackageInterface $package): ?string
    {
        foreach ($repo->getPackages() as $other) {
            if ($other->getName() !== $package->getName()
                && $this->supports($other->getType())
                && $this->getInstallPath($other) === $this->getInstallPath($package)) {
                return $other->getPrettyName();
            }
        }

        return null;
    }

    /**
     * Refuses to change a module folder that isn't the app's own copy: a symlink, a git
     * checkout, or anything resolving outside the modules directory. Every step that deletes
     * or rewrites module files calls this right before it does.
     *
     * A folder Composer has just placed is the app's even with a `.git` in it: a path
     * repository with `symlink: false` copies the whole source, history included.
     *
     * @throws ModuleInstallerException
     */
    protected function assertOwnCopy(string $installPath, bool $placedByComposer = false): void
    {
        if (! file_exists($installPath) && ! is_link($installPath)) {
            return;
        }

        $modules = realpath($this->getBaseInstallationPath());
        $real = realpath($installPath);

        if (is_link($installPath) || (! $placedByComposer && file_exists($installPath.'/.git')) || $modules === false || $real === false
            || ! str_starts_with($real, $modules.DIRECTORY_SEPARATOR)) {
            throw new ModuleInstallerException(
                "Refusing to change {$installPath}: it is a symlink, a git checkout, or outside {$this->getBaseInstallationPath()}/. "
                .'The installer only changes its own copy of a module.'
            );
        }
    }

    /**
     * A path repository outside the app is symlinked by default, so anything the installer
     * then does to the module happens in that source folder. Stops before Composer creates
     * the link, unless the app opts in with `extra.module-allow-symlink`.
     *
     * @throws ModuleInstallerException
     */
    protected function refuseSymlinkedSourceOutsideApp(PackageInterface $package): void
    {
        // Composer's own choice: an explicit `symlink` option wins, then COMPOSER_MIRROR_PATH_REPOS.
        $symlink = $package->getTransportOptions()['symlink'] ?? ! getenv('COMPOSER_MIRROR_PATH_REPOS');

        if ($package->getDistType() !== 'path' || $symlink === false) {
            return;
        }

        if ($this->composer && ($this->composer->getPackage()->getExtra()['module-allow-symlink'] ?? false)) {
            return;
        }

        $source = $package->getDistUrl() ? realpath($package->getDistUrl()) : false;

        if ($source === false) {
            return;
        }

        // Inside the app (its own modules/* path repository) the link points at itself.
        foreach ([getcwd() ?: '.', $this->getBaseInstallationPath()] as $inside) {
            $inside = realpath($inside);
            if ($inside !== false && ($source === $inside || str_starts_with($source, $inside.DIRECTORY_SEPARATOR))) {
                return;
            }
        }

        throw new ModuleInstallerException(
            "{$package->getPrettyName()} comes from {$source}, outside this app, through a symlink. "
            .'Installing it would change that folder. Copy it instead: add "options": {"symlink": false} '
            .'to its path repository, or set "extra": {"module-allow-symlink": true} to allow the link.'
        );
    }

    /** Where module backups go: inside the app, ignored by Laravel's storage/app/.gitignore. */
    protected function getBackupRoot(): string
    {
        return (getcwd() ?: '.').'/storage/app/module-backups';
    }

    /**
     * Archives the module folder, dotfiles included, before an update or removal changes it,
     * and keeps the newest `extra.module-backups` archives (default 3, 0 turns backups off).
     * Restore one with: tar -xzf <archive> -C <modules dir>
     */
    protected function backupModule(string $installPath, PackageInterface $package): void
    {
        $keep = (int) ($this->composer?->getPackage()?->getExtra()['module-backups'] ?? self::DEFAULT_BACKUPS);

        if ($keep < 1 || ! is_dir($installPath) || is_link($installPath)) {
            return;
        }

        $dir = $this->getBackupRoot().'/'.basename($installPath);
        // A branch version (dev-feature/foo) has slashes; the archive is one file.
        $version = preg_replace('/[^A-Za-z0-9._-]+/', '-', $package->getPrettyVersion());
        $archive = $dir.'/'.date('Ymd-His').'-'.$version.'.tar.gz';
        (new SymfonyFilesystem)->mkdir($dir);

        (new Process(['tar', '-czf', $archive, '-C', dirname($installPath), basename($installPath)]))->mustRun();
        $this->io->write("  - Backed up <info>{$package->getPrettyName()}</info> to {$archive}");

        $archives = glob($dir.'/*.tar.gz') ?: [];
        sort($archives);
        foreach (array_slice($archives, 0, max(0, count($archives) - $keep)) as $old) {
            unlink($old);
        }
    }
}
