# PHP RFC: PHAR 2.0.0

- Version: 0.1
- Date: 2026-12-31
- Author: Alexander Gerasimov (GitHub: xl32, wiki: codeguard)
- Status: Draft
- Implementation: <https://github.com/xl32/php-src/tree/phar2> (prototype)
- Target version: PHP 8.7

## Introduction

A PHAR puts an application into one file, but the application then runs slower than from a directory. In each request PHP reads the list of files again and checks the signature of the whole archive. Compression makes the archive smaller, but each file is compressed alone, so code that repeats in many files is stored many times.

This RFC proposes version 2.0.0 of the PHAR format. Files are compressed together with zstd, the index is compressed too, and PHP keeps the index in memory between requests and searches in it directly. The same Laravel application with 6,358 files:

|  | Directory | PHAR | PHAR with gzip | PHAR 2.0.0 |
|----|----|----|----|----|
| Size | 16.7 MB | 17.2 MB | 5.1 MB | 2.8 MB |
| Later page in PHP-FPM | 2.9 ms | 20.0 ms | 9.4 ms | 2.9 ms |
| Start of PHP-FPM and first page | 54 ms | 69 ms | 76 ms | 49 ms |
| `artisan schedule:run` | 40 ms | 55 ms | 67 ms | 35 ms |
| 100 of these commands at the same moment | 1.22 s | 1.54 s | 1.92 s | 1.06 s |
| File system calls of one command | 4,011 | 5,939 | 8,264 | 1,981 |

All of these use `opcache.file_cache`, filled before the measurement. The results without it are at the end.

## Why not only the opcode cache

Most of the speed of the first request comes from `opcache.file_cache`, which exists already. Its files cannot replace an archive. They work only with the exact build of PHP that wrote them, so they have to be created again for each update of PHP.

A PHAR contains source code. One archive runs on every version of PHP that can read its format, on every platform. This stays so in version 2.0.0. The archive is what a project distributes, and the opcode cache is created by the PHP that runs it.

## Proposal

### Creating an archive

``` php
$phar = new Phar('app.phar');
$phar->buildFromDirectory('/build/app');
$phar->stripComments();
$phar->compressFiles(Phar::ZSTD);
```

`compressFiles(Phar::ZSTD)` writes version 2.0.0. Without it, PHAR writes the same format as today. `decompressFiles()` and `compressFiles(Phar::GZ)` turn an archive back into version 1. Files can be added, changed and deleted as before, and each change writes the whole archive again.

All files are compressed together, so `PharFileInfo::compress()` and `PharFileInfo::decompress()` throw a `BadMethodCallException` for a file in such an archive. Tar and zip archives do not support `Phar::ZSTD`.

### Phar::stripComments()

``` php
public function stripComments(bool $keepDocComments = false): void
```

It removes comments and indentation from PHP files. Line breaks stay, so line numbers in errors and stack traces still fit the source. Files with `__halt_compiler()` and files that PHP cannot tokenize stay as they are. A first line with `#!` is removed, because `include` would print it.

It works for every PHAR version and is a separate step, because it changes the files:

- Some libraries read doc comments at run time. For them there is `$keepDocComments`.
- Licence notices in comments are removed. The project has to ship them in another file if the licence requires it.

The unstripped Laravel application (6,800 files, 30.9 MB as PHAR 1) becomes 4.7 MB with `Phar::ZSTD`, and 3.4 MB if comments are stripped too. The archive in the table is smaller because the tests and documentation of the packages were left out.

### Reading an archive

No code has to change. `phar://` paths, `Phar` objects, stubs, aliases, metadata and signatures work as before. `Phar::getVersion()` returns `2.0.0`.

- **The index stays in memory** between requests, in each process. In each request PHP calls `stat()` once and reads the index again if the file has changed. `phar.cache_list` is not needed. This is done only while `phar.readonly` is on, and for up to 16 archives per process. For the application above it takes about 1 MB per process.
- **The index is used as it is in the file.** Its names are sorted, so PHP finds a file or lists a directory with a binary search. Version 1 creates an entry in memory for every file each time it reads an archive. Here PHP does this only for files that are used, or for all of them when code lists or changes the whole archive.
- **A block is unpacked when a file in it is read**, not when the file is opened. OPcache opens files whose opcodes it has already, and then nothing is unpacked. Up to 16 unpacked blocks are kept until the end of the request.
- **The signature covers the stub and the index.** The index contains the SHA-256 hash of each block, which is checked before the block is unpacked. A damaged byte is still found wherever it is, but PHP no longer reads the whole archive to check it.

## Format

Numbers are little-endian, except for the version. A string is a uint32 length and its bytes.

1.  Stub, up to and including `__HALT_COMPILER(); ?>` and a line break
2.  uint32: length of the header, without this field
3.  uint32: 0
4.  uint16: version, 0x2000, big-endian as in version 1
5.  uint32: flags, 0. Archives with unknown flags are refused.
6.  uint32: size of the unpacked index
7.  Index, one zstd frame
8.  uint32: type of the signature. SHA-256, SHA-512 and OpenSSL with one of them are allowed, MD5 and SHA-1 are not.
9.  uint32: length of the signature
10. Signature of everything before its type
11. Blocks, one zstd frame each

The index:

1.  string: alias, or empty
2.  string: serialized metadata, or empty
3.  uint32: number of blocks. For each block:
    1.  uint32: compressed size
    2.  uint32: size
    3.  32 bytes: SHA-256 of the compressed block
4.  uint32: number of files
5.  uint32: size of the names
6.  uint32: size of the metadata of the files
7.  Five columns, each with one uint32 for every file:
    1.  number of the block that has the contents, 0 for an empty file or a directory
    2.  size
    3.  modification time
    4.  permissions
    5.  0, or 1 + the position of its metadata
8.  Names, sorted by bytes, each with a zero byte behind it. The name of a directory ends with `/`.
9.  Metadata of the files, as strings

The files of a block are stored one after the other, in the order of the index. A file never continues in the next block. PHP checks all of this when it reads the index, because an archive with a valid signature can still have a wrong index.

How files are divided into blocks is up to the writer. The prototype sorts PHP files by path and starts a new block after 256 KB. Every other file gets its own block, because such files can be read in each request.

## Older versions of PHP

PHP 8.6 and older cannot read version 2.0.0. They only check that the version is not too low, so a new number alone would not stop them. Version 1 has the number of files in the field that is 0 here, and it refuses an archive without files. PHP 8.5.14 and 8.6.1 stop with this error:

    in phar "app.phar", manifest claims to have zero entries.  Phars must have at least 1 entry

The stub is still plain PHP. It can check `defined('Phar::ZSTD')` first and print a better message. `Phar::canCompress()` does not help here, because older versions return `true` for a type they do not know.

## Backward incompatible changes

None for existing archives. A class that extends `Phar` and has its own `stripComments()` method or `ZSTD` constant can conflict with the new ones.

## Dependency

The format needs libzstd 1.4.0 or newer. In the prototype it is optional (`--with-phar-zstd`). `Phar::canCompress(Phar::ZSTD)` tells whether it is available.

## Not included

- `realpath()` and `glob()` do not work with `phar://` paths, as today. Some frameworks rely on them, among them Laravel. This is [discussed separately](https://news-web.php.net/php.internals/133569) and does not depend on the format.
- An archive cannot be a working directory. `proc_open()` and `chdir()` fail with a `phar://` path, as today, so the scheduler of Laravel cannot start commands from a PHAR.
- Libraries that open files themselves, such as FreeType in `imagettftext()`, cannot read from an archive.

## Open questions

- Should the default of `stripComments()` be to keep doc comments?
- Should libzstd be required for ext/phar, so that every PHP can read every archive?
- Could the index be in the shared memory of OPcache instead of in each process?
- Reading any part of a large file unpacks all of it. Should large files be split into several blocks?

## Tests and measurement

The prototype passes all tests of ext/phar that can run on the test machine (485; 141 were skipped, for example those for bz2 and Windows), also with AddressSanitizer and UndefinedBehaviorSanitizer, with ZTS and in a build without libzstd. New tests cover these cases:

- Every single byte of an archive is changed, and it is cut at every length. PHP reports an error each time.
- Archives with a valid signature and a wrong index are refused.
- Each path gives the same answer as in version 1. For the Laravel application this was also compared for 28,290 existing and missing paths.

It has not been tested on Windows or on a big-endian machine.

Known gap: when some damaged archives are refused, an error message is not freed until the end of the request.

PHP 8.7.0-dev, Laravel 13.50.0, 4 CPU cores in Docker. All variants contain the same files, with comments stripped. PHP had the [realpath() and glob() prototype](https://github.com/xl32/php-src/pull/2) applied too, because Laravel needs it to run from a PHAR without changes. The [benchmark](https://github.com/xl32/phxl/tree/main/bench) is the one of phxl, with one more archive ([bench.patch](bench.patch)). Medians, without and with the file cache:

|  | Directory | PHAR | PHAR with gzip | PHAR 2.0.0 |
|----|----|----|----|----|
| Start and first page, no file cache | 186.1 ms | 201.2 ms | 206.8 ms | 201.5 ms |
| Start and first page, file cache | 54.4 ms | 68.9 ms | 75.8 ms | 49.3 ms |
| Later page, no file cache | 2.64 ms | 19.90 ms | 9.35 ms | 2.81 ms |
| Later page, file cache | 2.93 ms | 19.97 ms | 9.37 ms | 2.90 ms |
| `schedule:run`, no file cache | 105.5 ms | 119.9 ms | 137.1 ms | 121.4 ms |
| `schedule:run`, file cache | 40.3 ms | 54.6 ms | 66.9 ms | 35.2 ms |
| 100 at once, no file cache | 3.04 s | 3.43 s | 3.89 s | 3.52 s |
| 100 at once, file cache | 1.22 s | 1.54 s | 1.92 s | 1.06 s |

Without the file cache, a new process has to unpack and compile the code, and a directory is faster. Compressing the unstripped application took 17 seconds, because the prototype uses the highest level of zstd.
