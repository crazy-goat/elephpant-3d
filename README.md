# elephpant-3d

A command line program that makes a 3D-printable model of the elePHPant, the PHP mascot.
It writes a 3MF or an STL file. The program is pure PHP and has no dependencies.

![One color and three colors, without a base and with a base](preview.png)

## Requirements

On Linux, the files `elephpant-linux-x86_64` and `elephpant-linux-aarch64` have PHP inside. They need nothing else.

For `elephpant.phar`:

- PHP 8.2 or newer, 64-bit, on Linux or macOS, with the `phar` extension.
- The `zlib` extension is optional. Without it, the 3MF file is not compressed.
- The `opcache` extension is optional. It makes the program faster.

Windows is not tested.

## Installation

Download one file from the [latest release](https://github.com/crazy-goat/elephpant-3d/releases/latest):

| File | Use it for |
|---|---|
| `elephpant.phar` | A computer with PHP |
| `elephpant-linux-x86_64` | Linux without PHP, Intel or AMD processor |
| `elephpant-linux-aarch64` | Linux without PHP, ARM processor |

Then make the file executable:

```bash
chmod +x elephpant.phar
```

The file `checksums.txt` contains the SHA-256 checksums of the files.

You can also run the program from a clone of this repository, without Composer:

```bash
bin/elephpant --help
```

## Usage

```bash
./elephpant.phar -H 60
./elephpant.phar -H 80 --color
./elephpant.phar -H 100 --color -t "Hello PHP" -o gift.3mf
```

| Option | Meaning |
|---|---|
| `-H`, `--height` | Height of the whole figure in mm, including the base. Range: 25–250. Default: 60. |
| `-c`, `--color` | Three colors. Without this option, the model has one color. |
| `-b`, `--base` | Puts the elePHPant on a base. |
| `-t`, `--text` | Text on both sides of the base. This option also turns on the base. `\n` starts a new line. |
| `--base-color` | `blue`, `white`, `black` or a filament number. It works only with `--color`. |
| `--text-color` | The same values. It works only with `--color` and `--text`. |
| `-o`, `--output` | A `.3mf` or `.stl` file. |
| `-f`, `--force` | Overwrites an existing file. |

The command `./elephpant.phar --help` shows all options.

## Colors

- The elePHPant has three parts: blue, white and black. The default filament numbers are 2, 1 and 4.
- The option `--filaments` changes these numbers.
- The base and the text are separate parts. By default, the base is black and the text is white.
- If the base is white, the default text color is black.
- The STL format does not store colors. With `--color`, the program writes a separate STL file for each part.

## Slicer

The 3MF file has the layout of OrcaSlicer and the slicers that come from it. We tested it with ElegooSlicer 1.5.3.5.

1. Open the 3MF file. The slicer shows a message that it loads only the geometry. Click **OK**.
2. Make sure that the project has all filament numbers of the model.
3. Slice the model. Then look at the preview of the layers and decide if you need supports.

The command line mode of ElegooSlicer stops with an error when it reads the file. The normal window works.

## Speed

| Model | Apple Silicon | Laptop with an x86-64 processor |
|---|---|---|
| 60 mm, three colors, base | 1.1 s | 7.5 s |

On x86-64, the program does not use the JIT compiler of PHP, because the compiler gives wrong meshes there.
The Linux executables work without the JIT compiler too.

## Development

```bash
composer install    # development tools only
composer build      # makes elephpant.phar
composer test
composer lint
```

See [AGENTS.md](AGENTS.md) for the structure of the code and [docs/workflow.md](docs/workflow.md) for the process.

## Credits and licenses

- The code has the [MIT license](LICENSE).
- [Vincent Pontier](https://www.php.net/elephpant.php) designed the elePHPant. This project makes a fan model of it.
  The MIT license of the code gives no rights to the design of the mascot.
- The letters "php" on the model follow the [PHP logo](https://www.php.net/download-logos.php) by Colin Viebrock
  ([CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/)). We changed the shape for 3D printing.
- The text on the base uses the DejaVu Sans Bold font. See [its license](assets/LICENSE_DEJAVU).

This project is not a part of the PHP project, and the PHP Group does not endorse it.
