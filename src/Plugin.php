<?php

namespace Saucebase\ModuleInstaller;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\IO\IOInterface;
use Composer\Package\AliasPackage;
use Composer\Package\PackageInterface;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\PrePoolCreateEvent;
use Composer\Repository\LockArrayRepository;
use Composer\Semver\Comparator;
use Composer\Semver\Constraint\Constraint;

class Plugin implements EventSubscriberInterface, PluginInterface
{
    private IOInterface $io;

    private Installer $installer;

    public function activate(Composer $composer, IOInterface $io)
    {
        $this->io = $io;
        $this->installer = new Installer($io, $composer);
        $composer->getInstallationManager()->addInstaller($this->installer);
    }

    public function deactivate(Composer $composer, IOInterface $io)
    {
        $installer = new Installer($io, $composer);
        $composer->getInstallationManager()->removeInstaller($installer);
    }

    public function uninstall(Composer $composer, IOInterface $io)
    {
        $installer = new Installer($io, $composer);
        $composer->getInstallationManager()->removeInstaller($installer);
    }

    public static function getSubscribedEvents(): array
    {
        return [PluginEvents::PRE_POOL_CREATE => 'skipUpdates'];
    }

    /**
     * Keeps the modules listed under `skip-updates` in saucebase.json at their locked version. Composer
     * picks versions from this pool, so with the others gone, the lock file and the module's folder
     * stay on the same version.
     */
    public function skipUpdates(PrePoolCreateEvent $event): void
    {
        $locked = $event->getRequest()->getLockedRepository();

        // Without a lock file there is no version to stay at.
        if ($locked === null) {
            return;
        }

        // `composer install` takes every locked version as given, so there is nothing to skip.
        foreach ($event->getRequest()->getFixedPackages() as $fixed) {
            if ($locked->hasPackage($fixed)) {
                return;
            }
        }

        foreach ($this->installer->getSkippedModules() as $module) {
            $found = $this->findModules($locked, $module);

            if ($found === []) {
                $this->io->writeError("<warning>\"{$module}\" in skip-updates in saucebase.json is not an installed module, so it has no effect. Use the name of its folder in modules/.</warning>");

                continue;
            }

            foreach ($found as $current) {
                $this->holdPackage($event, $current, $locked);
            }
        }
    }

    /** @return PackageInterface[] More than one when modules of different vendors share the folder. */
    private function findModules(LockArrayRepository $locked, string $module): array
    {
        return array_filter($locked->getPackages(), fn (PackageInterface $package): bool => ! $package instanceof AliasPackage
            && $this->installer->supports($package->getType())
            && basename($this->installer->getInstallPath($package)) === $module);
    }

    private function holdPackage(PrePoolCreateEvent $event, PackageInterface $current, LockArrayRepository $locked): void
    {
        $kept = $others = [];
        $newest = null;

        foreach ($event->getPackages() as $package) {
            if ($package->getName() !== $current->getName()) {
                $others[] = $package;

                continue;
            }

            $real = $package instanceof AliasPackage ? $package->getAliasOf() : $package;
            $sameVersion = $real->getVersion() === $current->getVersion();

            // The app's `modules/*` repository offers the module's own folder too. Locked as that, it has no
            // original to merge from, and the next update would replace the app's changes.
            if ($real->getDistType() === 'path' && $current->getDistType() !== 'path') {
                continue;
            }

            // A branch, or a tag that was moved, keeps its version; only its commit tells. A local folder is the app's own copy.
            if ($sameVersion && ($real->getDistType() === 'path' || $this->isSameCommit($real, $current))) {
                $kept[] = $package;
            } elseif (($sameVersion && $real->isDev()) || Comparator::greaterThan($real->getVersion(), ($newest ?? $current)->getVersion())) {
                $newest = $real;
            }
        }

        // No repository offers the locked version any more (withdrawn, or the branch moved on): the lock file still has it.
        if ($kept === []) {
            $kept = $this->lockedWithRequirements($current, $locked, $others);
        }

        $event->setPackages([...$others, ...$kept]);

        if ($newest !== null) {
            $this->io->writeError(sprintf(
                '<warning>%s stays at %s: its updates are off (skip-updates in saucebase.json). %s is available.</warning>',
                $current->getPrettyName(),
                $current->getFullPrettyVersion(),
                $newest->getFullPrettyVersion(),
            ));
        }
    }

    private function isSameCommit(PackageInterface $a, PackageInterface $b): bool
    {
        return $a->getDistReference() === $b->getDistReference() && $a->getSourceReference() === $b->getSourceReference();
    }

    /**
     * The locked package, with the locked version of each package it requires that the pool can't
     * provide: Composer loaded the requirements of the versions on offer, and this one isn't.
     *
     * @param  PackageInterface[]  $pool
     * @return PackageInterface[]
     */
    private function lockedWithRequirements(PackageInterface $current, LockArrayRepository $locked, array $pool): array
    {
        $added = $locked->findPackages($current->getName());

        for ($i = 0; $i < count($added); $i++) {
            foreach ($added[$i]->getRequires() as $link) {
                foreach ([...$pool, ...$added] as $package) {
                    if ($package->getName() === $link->getTarget()
                        && $link->getConstraint()->matches(new Constraint('==', $package->getVersion()))) {
                        continue 2;
                    }
                }

                array_push($added, ...$locked->findPackages($link->getTarget(), $link->getConstraint()));
            }
        }

        return $added;
    }
}
