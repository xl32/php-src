# PHP RFC: realpath() and glob() for phar:// paths

- Version: 0.1
- Date: 2026-12-30
- Author: Alexander Gerasimov (GitHub: xl32)
- Status: Draft
- Implementation: <https://github.com/xl32/php-src/pull/2> (prototype)
- Target version: PHP 8.7

## Introduction

Most file functions accept `phar://` paths: `include`, `fopen()`, `file_exists()`, `scandir()` and `DirectoryIterator` all work inside a PHAR archive. `realpath()` and `glob()` do not. For a file that exists, `realpath()` returns `false` and `glob()` returns an empty array. Neither raises an error, so code that works in a directory finds nothing once it is packaged.

Laravel's configuration loader shows the effect. This is the current code, shortened:

``` php
$configPath = realpath($app->configPath());

if (! $configPath) {
    return [];
}

foreach (Finder::create()->files()->name('*.php')->in($configPath) as $file) {
    $files[/* name */] = $file->getRealPath();
}
```

With three configuration files, this method returns three entries when it runs from a directory and none when it runs from a PHAR. With this RFC it returns three in both cases, and Laravel needs no change.

## Use in existing code

A scan of the 1,000 most popular Composer packages (999 could be downloaded; tests, fixtures, stubs and examples excluded) found:

| Call                         | Calls | Packages |
|------------------------------|-------|----------|
| `realpath()`                 | 1,018 | 214      |
| `SplFileInfo::getRealPath()` | 304   | 75       |
| `glob()`                     | 154   | 85       |

Most of these calls never see a `phar://` path. However, 86 of the `realpath()` and `glob()` calls, in 46 packages, build the path from `__DIR__` or `__FILE__` and therefore fail when the package itself is inside a PHAR.

Several packages already work around the problem:

- Symfony Config does not call `glob()` if the path starts with `phar://` and searches with Finder instead.
- Yii 2 skips `realpath()` for the base path of a module if it starts with `phar://`.
- PHP_CodeSniffer has its own `realpath()` function for PHAR files.
- laminas-view tests for the failure and explains it in a comment: "Do not try to expand phar paths (realpath + phars == fail)".

## Proposal

### realpath() and SplFileInfo::getRealPath()

For a `phar://` path that exists, both return its canonical form, which is the string `__FILE__` has when that file is included. For a path that does not exist they return `false`, as before.

``` php
realpath('phar:///srv/app.phar/src/../config/app.php');
// before: false
// after:  "phar:///srv/app.phar/config/app.php"
```

- `.`, `..` and repeated slashes are removed, and so is a trailing slash. The root of an archive is `phar:///srv/app.phar`.
- An alias is replaced by the path of the archive.
- Symbolic links in the path of the archive are resolved.
- If the path names a symbolic link stored in a tar archive, the link is resolved. A broken link gives `false`.

### glob(), GlobIterator and glob://

Patterns can match entries inside an archive. All flags work as they do for directories.

``` php
glob('phar:///srv/app.phar/config/*.php');
// before: []
// after:  ["phar:///srv/app.phar/config/app.php", "phar:///srv/app.phar/config/db.php"]
```

The name of the archive itself is not expanded: `glob('phar:///srv/*.phar/index.php')` returns an empty array.

### What does not change

- Other stream wrappers, including those written in PHP, behave as before.
- Relative paths are still relative to the current directory, also in code that runs from a PHAR and after `Phar::interceptFileFuncs()`. A command-line tool shipped as a PHAR calls `glob('*.php')` to find the files of its user, not its own.

## Implementation

`php_stream_wrapper_ops` gets one optional function, `url_realpath`. A wrapper that provides it takes part in `realpath()` and `glob()`. In this RFC only the PHAR wrapper does.

`glob()` reads directories through the `opendir` and `stat` functions of the wrapper. The glob code bundled with PHP already has hooks for this (`GLOB_ALTDIRFUNC`), and thread-safe builds use them today for relative paths.

### Earlier proposal

The [2022 RFC on glob() and stream wrappers](https://wiki.php.net/rfc/glob_streamwrapper_support) covered every wrapper. Its author withdrew it before a vote because the C library of Alpine Linux does not support `GLOB_ALTDIRFUNC`. Two things are different now:

- Since PHP 8.5, [PHP uses its own glob code on all platforms](https://github.com/php/php-src/pull/18164) by default, so Alpine is no longer a special case.
- In the [discussion of 2022](https://github.com/php/php-src/issues/9224), maintainers noted that `glob()` makes no sense for `data:` and cannot work for `http://`. Here a wrapper has to opt in, and neither of these does.

## Backward Incompatible Changes

Code can see a string or a list of files where it got `false` or an empty array before.

- `realpath($path) ?: $path` now gives the canonical path instead of the original one. Both name the same file.
- Code that uses `realpath()` only to test whether user input names an existing file will accept `phar://` paths, as `file_exists()` already does. The usual check that the result starts with an allowed directory still rejects them, because the result starts with `phar://`.
- `realpath()` and `glob()` now open the archive, as `file_exists()` already does. Since PHP 8.0 this [does not unserialize its metadata](https://wiki.php.net/rfc/phar_stop_autoloading_metadata). `open_basedir` applies to the archive.

Ten of the scanned packages mention `phar://` close to one of these calls. None of them depends on the old result.

## Proposed PHP Version(s)

Next PHP 8.x (8.7).

## RFC Impact

### To the Ecosystem

No syntax changes, so IDEs, static analysers and formatters are not affected. The workarounds listed above keep working and can be removed once a package requires the new version.

### To Existing Extensions

Extensions that define a stream wrapper have to be recompiled, as for every minor version. The new field is the last one and may be left out of the initializer.

### To SAPIs

None.

## Open Issues

1.  PHP can still be built with `--enable-system-glob`. If the C library then lacks `GLOB_ALTDIRFUNC`, as on Alpine, `glob()` keeps returning an empty array for `phar://`. Is a note in the documentation enough?

## Future Scope

- Stream wrappers written in PHP could opt in with an optional method. That would cover virtual file systems, which was the case behind the 2022 proposal.
- `file://` paths could be supported in the same way.

## Voting Choices

Primary vote requiring a 2/3 majority to accept the RFC:

Support phar:// paths in realpath() and glob() as outlined in the RFC?

- Yes
- No
- Abstain

## Patches and Tests

The [prototype](https://github.com/xl32/php-src/pull/2) is based on the master branch of 2026-12-29 and has four new tests.

- The new tests pass in debug builds with and without thread safety, with OPcache and the tracing JIT, and in a build that uses the `glob()` of glibc.
- About 5,900 existing tests (ext/phar, ext/standard, ext/spl, ext/zlib and tests/) show no new failures compared with an unpatched build.
- The tests for PHAR, zip, files, directories and SPL pass with the address and undefined behaviour sanitizers.
- For ordinary paths, no difference in the speed of `realpath()` and `glob()` was measurable.

Known gap: if the memory limit is reached while `glob()` reads an archive, the results collected so far are not freed until the process ends.

## References

- Request from 2022: <https://github.com/php/php-src/issues/9224>
- RFC from 2022: <https://wiki.php.net/rfc/glob_streamwrapper_support>
- Bundled glob code on all platforms: <https://github.com/php/php-src/pull/18164>
- Scan script: <https://github.com/xl32/php-src/tree/phar-realpath-glob/docs/rfc-phar-paths/scan>

## Rejected Features

- Enabling every wrapper that can list a directory: `glob()` would then send a network request per directory for `ftp://`.
- Resolving relative paths against the running PHAR: this would change what existing command-line tools find.
- New functions for PHAR paths: existing libraries would have to be changed to call them.

## Changelog

- 2026-12-30: Initial version
