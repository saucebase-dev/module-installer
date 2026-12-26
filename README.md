# Saucebase Module Installer

[![PHP Version](https://img.shields.io/badge/PHP-8.4%2B-777BB4?logo=php&logoColor=white)](#requirements)
[![Composer](https://img.shields.io/badge/Composer-2.x-885630?logo=composer&logoColor=white)](#requirements)
[![Tests](https://github.com/saucebase-dev/module-installer/actions/workflows/php.yml/badge.svg)](https://github.com/saucebase-dev/module-installer/actions/workflows/php.yml)
[![License](https://img.shields.io/badge/License-MIT-0A7EA4)](#license)

> [!TIP]
> **Full documentation:** [docs.saucebase.dev/core/modules](https://docs.saucebase.dev/core/modules/)

A Composer plugin that installs Saucebase modules into the correct directory. It ships with `saucebase/core`, so every module your project requires is placed where the app can find and load it.

## How It Works

- Registers a Composer installer for a configurable module package type (defaults to `saucebase-module`, `saucebase-template` and `laravel-module`).
- Installs each module inside a configurable modules directory (`modules/` by default, lowercase).
- Derives the directory name from the package slug: `saucebase/example-module` → `modules/example-module`.
- On `composer update`, **merges** the new version into your existing module directory by default (a 3-way merge, as `git merge` does), keeping local edits. Conflicts are staged in the git index for review.
- Removes configurable directories (e.g. `.github`, `.git`) after each install or update.
- Deploys frontend framework files (Vue / React) based on the project's `saucebase.json` selection.
- Protects path-repository modules (symlinks or local `.git` clones) from being overwritten or deleted.
- Backs up a module's folder before an update or `composer remove` changes it, unless backups are off. On `composer remove` it then deletes the folder, except when `module-delete-on-remove` is `false` or another installed package uses the same folder. With backups off the folder stays unless `module-delete-on-remove` is `true`, and is then deleted without an archive.

## Requirements

- PHP 8.4 or newer
- Composer 2.x
- A Laravel app with `saucebase/core` (core already requires this plugin)

## Installation

`saucebase/core` already requires this package. When you install core, Composer pulls in the plugin and activates it through the `Saucebase\ModuleInstaller\Plugin` class. Composer runs a plugin only once you allow it, and refuses it outright when it cannot ask, so allow it first:

```bash
composer config allow-plugins.saucebase/module-installer true
```

Need the installer for a different Composer project? Require it directly:

```bash
composer require saucebase/module-installer
```

## Configuration Reference

All options live in the `extra` section of the **root** `composer.json`. Every key is optional.

| Key | Default | Description |
|---|---|---|
| `module-type` | `saucebase-module`, `saucebase-template` and `laravel-module` | Composer package type the installer handles. Setting it replaces all three defaults with that one type. |
| `module-dir` | `modules` | Directory modules are installed into. |
| `module-exclude-dirs` | `[".github", ".git"]` | Directories removed from each module after install/update. |
| `module-update-strategy` | `merge` | `merge` preserves local edits; `overwrite` replaces entirely. |
| `module-delete-on-remove` | `true` while backups are on | Deletes the module folder on `composer remove`, after backing it up. `false` keeps it. |
| `module-backups` | `3` | Backups kept per module before an update or removal changes its folder. `0` turns them off. |
| `module-allow-symlink` | `false` | Set to `true` to allow a symlinked path repository outside the app. |

Example (the Saucebase app configuration):

```json
{
    "extra": {
        "module-type": "saucebase-module",
        "module-dir": "modules"
    }
}
```

## Configuring the Module Type

The installer registers the `saucebase-module`, `saucebase-template` and `laravel-module` package types by default. Override it in the root package `extra` section:

```json
{
    "extra": {
        "module-type": "acme-module"
    }
}
```

The value replaces all three defaults, so any module packages must set their `composer.json` `type` to the same value.

## Configuring the Install Location

By default, modules are installed under `modules/` at the project root. Change this with the `module-dir` key:

```json
{
    "extra": {
        "module-dir": "custom-modules"
    }
}
```

With the configuration above, `saucebase/example-module` installs to `custom-modules/example-module`.

## Configuring Excluded Directories

After each install or update, the installer removes directories that should not land in production. The default list is `.github` and `.git`. Override it with `module-exclude-dirs`:

```json
{
    "extra": {
        "module-exclude-dirs": [".github", ".git", ".vscode", "tests"]
    }
}
```

The configured list replaces the default entirely. An empty list (`[]`) is ignored, and the default applies.

## Configuring Update Behaviour

By default, when you run `composer update`, the installer **merges** the new package version into your existing module directory rather than replacing it.

| Strategy | What happens on `composer update` |
|---|---|
| `merge` *(default)* | New files from the package are added. Files you edited are merged with the upstream changes (3-way, as `git merge` does). Conflicts between your edits and upstream changes get conflict markers in the file and, when the module is inside a git repository, are staged in the git index (both sides visible in `git diff`). Outside git, look for the markers yourself. |
| `overwrite` | The module directory is replaced entirely with the new package contents. All local edits are lost. |

### Keeping your customisations (default)

No configuration needed. Running `composer update` merges each module file:

| File | Result |
|---|---|
| You did not change it | You get the new version. |
| You changed it | Your copy, the old version and the new version are merged. |
| You changed it, the new version did too, and it is binary (an image, a font) | Yours stays. The new version is saved next to it, see [below](#binary-files). |
| You added it | It stays. |
| You deleted it | It comes back with the new version. |
| The new version deletes it | It is deleted, also when you changed it. Your copy is in the [backup](#backups), if backups are on. |

> **Note:** Files whose names start with a dot, such as `.gitignore`, and every file inside a folder whose name starts with a dot, such as `.config/settings.json`, are not merged: the new version replaces yours, and one you added is dropped. With backups off it is gone.

The old version is downloaded again from where the module was published. If that download fails, the update stops and your folder stays as it was.

A module at its newest version can be locked as your own `modules/` folder. If its version is not published any more, or it is a branch, there is nothing to merge from then: the new version replaces the folder, with a warning, and your copy is in the [backup](#backups), if backups are on.

### Merge conflicts

When both you and the upstream package changed the same text file and the edits overlap, the installer stages a 3-way conflict in the git index (stages 1/2/3). The working-tree file contains standard conflict markers and `git status` shows it as a conflict for normal resolution via `git mergetool` or your editor.

### Binary files

An image, font or other binary file can't be merged. When both you and the upstream package changed one, your file stays, the package's is saved next to it as `<file>.upstream` (for example `logo.png.upstream`), and the installer prints a warning. It is not a git conflict. To take the package's version, move it over yours; otherwise delete it. A different file already using that name is never overwritten: the copy is then saved as `logo.png.upstream-2`, and so on.

### Full overwrite (CI / reproducible builds)

Set the strategy to `overwrite` to produce an exact copy of the package on every update:

```json
{
    "extra": {
        "module-update-strategy": "overwrite"
    }
}
```

This is recommended for CI pipelines and staging environments where reproducibility matters more than preserving local changes.

### Turning a module's updates off

List the module's folder name under `skip-updates` in `saucebase.json`:

```json
{
    "framework": "vue",
    "skip-updates": ["blog"]
}
```

`composer update` then keeps the module at the version in `composer.lock`, and its folder as it is. Packages the module requires still update, within the versions it allows. When it leaves out a newer version, security fixes included, it says so:

```
saucebase/blog stays at v3.5.2: its updates are off (skip-updates in saucebase.json). v3.6.0 is available.
```

If another package needs a newer version of the module, Composer stops with a conflict and changes nothing. `composer install` is not affected. Take the module off the list to update it again: the merge starts from the version you stayed at, so your changes are kept.

### Getting a completely fresh copy of a module

With the `merge` strategy (default), delete the module directory and run `composer update`:

```bash
rm -rf modules/example-module
composer update vendor/example-module
```

The installer performs a clean install into the now-empty path.

## Removing a Module

`composer remove` backs the module folder up to `storage/app/module-backups/` (see `module-backups`), then deletes it. A folder the installer doesn't own is never deleted: a symlink or a git checkout (`.git` folder or file) is refused, so a path repository's symlink or git folder stays. A path repository copied without its `.git` is backed up and deleted like any other. A folder another installed module still uses stays too.

With `module-backups: 0` there is no backup, so the folder stays unless `module-delete-on-remove` is `true`. To always keep it:

```json
{
    "extra": {
        "module-delete-on-remove": false
    }
}
```

```
- Keeping the module directory (module-delete-on-remove is off); delete it to finish removing the module: modules/example-module
```

Delete the folder yourself then: an app with Saucebase core refuses to boot with a module folder Composer doesn't autoload.

## Safety

The installer only ever changes its own copy of a module in `modules/`. Before it deletes or
rewrites anything there, it checks the folder is a real directory inside `modules/`, not a
symlink and not a git checkout, and stops with an error otherwise.

### Backups

Before an update or a removal changes a module's folder, the installer archives it, hidden files
included, to `storage/app/module-backups/<module>/<date>-<version>.tar.gz`. Laravel's
`storage/app/.gitignore` already keeps them out of git. The newest three are kept per module; set
`module-backups` to change that, or `0` to turn them off. To restore one, extract it first, then swap the folders, so no file of the new version stays behind and a wrong archive path leaves the module in place:

```bash
tmp=$(mktemp -d) && tar -xzf storage/app/module-backups/billing/20261101-120000-v2.1.0.tar.gz -C "$tmp" \
  && rm -rf modules/billing && mv "$tmp/billing" modules/billing
```

### Path repositories outside the app

A `path` repository is symlinked by default, so a module from a folder outside the app would be
changed in that folder (its `.git`, `.github` and unused framework files removed). The installer
refuses it and prints the fix. Copy the module instead:

```json
{
    "repositories": [
        { "type": "path", "url": "../my-modules/*", "options": { "symlink": false } }
    ]
}
```

To keep the link anyway, set `"module-allow-symlink": true`. The installer then leaves the
linked module as it is.

## Frontend Framework Support

When a module ships JavaScript resources for multiple frameworks (Vue or React), the installer copies only the files for the active framework flat into `resources/js/` and removes the other framework subdirectories.

The active framework is read from `saucebase.json` in the project root:

```json
{
    "framework": "vue"
}
```

Valid values are `vue` and `react`. If `saucebase.json` is absent, unreadable, or has `"contributor": true`, no framework files are copied and all framework subdirectories are left in place. If a module has `resources/js/` but no folder for the active framework, the install fails with an error.

Module packages should ship framework files under subdirectories matching the framework name:

```
resources/
  js/
    vue/
      Component.vue
    react/
      Component.tsx
```

After install with `"framework": "vue"` active, the result is:

```
resources/
  js/
    Component.vue   ← copied flat from vue/
```

## Creating Saucebase Modules

To ship a module that works with this installer:

1. Set the package `type` in the module `composer.json` to whatever the application expects (e.g. `saucebase-module`).
2. Organise module code inside the directory the installer will create (e.g. `modules/your-module-name`).
3. Have consumers install the module through Composer:

   ```bash
   composer require vendor/your-module-name
   ```

   The plugin derives the install directory from the package slug. `vendor/your-module-name` installs to `modules/your-module-name` (or the configured `module-dir`).

See [Building modules](https://docs.saucebase.dev/core/building-modules/) for the module layout.

## Local Development

Clone the repository and install dependencies:

```bash
composer install
```

Useful scripts:

- `composer test` — run the PHPUnit 12 suite (`tests/`).
- `composer lint` — apply Laravel Pint formatting; `composer lint:test` checks it, as CI does.
- `composer validate` — verify Composer metadata.

## License

Licensed under the [MIT License](./LICENSE).
