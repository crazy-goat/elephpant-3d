# elephpant-3d: guidelines for agents and contributors

Pure PHP generator of 3D-printable elePHPants. PHP 8.2+, no runtime dependencies.

## Commands

```bash
composer install         # development tools only
composer build           # elephpant.phar
bin/build-linux.sh       # elephpant-linux-<architecture>, only on Linux; needs elephpant.phar
composer test            # about 20 s on Apple Silicon
composer lint            # bin/lint.sh: PHP-CS-Fixer, Rector, PHPStan, shellcheck
composer lint-fix        # applies fixes first
ELEPHPANT=elephpant.phar composer test    # tests the phar in place of the source code
```

`bin/lint.sh` needs `shellcheck` on the `PATH`.

## Structure

| File | Purpose |
|---|---|
| `start.php` | Entry point, with its own autoloader |
| `src/Cli.php` | Options, error messages, and the order of the work |
| `src/Model.php` | The shape as a signed distance field (negative inside) |
| `src/Field2D.php` | 2D distance fields for the letters |
| `src/Font.php` | TTF reader and text layout |
| `src/Mesher.php` | Marching cubes in blocks of 8³ cells |
| `src/Mesh.php` | Triangle mesh of one part |
| `src/Writer.php` | STL, 3MF and ZIP |
| `src/Workers.php` | PHP processes for the parallel work |
| `bin/build-linux.sh` | One executable file: `micro.sfx` from static-php-cli and the phar |

## Rules

- **Pure PHP only.** No FFI, no other extensions that are necessary, no runtime packages.
- **A refactoring must not change the output.** Make the same model before and after the change with the same
  number of workers. Then compare the files with `cmp`. Also do not change the order of arithmetic operations.
- **Do not turn on the JIT compiler on x86-64.** It gives meshes with missing pieces there (seen with PHP 8.5.4
  and 8.6.1). The test `testWorkersMakeTheSameModelAsOneProcess` finds this error only when it runs on x86-64.
- The PHP settings of the worker processes are in `src/Workers.php` and, for the Linux executables, in
  `bin/build-linux.sh`. Change both.
- The order of triangles depends on the number of workers. Use `MeshReader::fingerprint()` to compare such models.
- `Model::jumpBox()` contains the smile and the mouth. If you move them, move the box too.
- `Model::body()` contains the ellipsoid and smooth-minimum formulas written out. It is the hottest code.
- Write everything in English.
