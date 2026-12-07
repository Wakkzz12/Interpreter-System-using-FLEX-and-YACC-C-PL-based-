# EECy IDE

A web IDE for the EECy programming language (CSC 112). Write EECy code, press **Run**, and the
page shows the same output `eecy.exe < input.txt` prints in cmd, plus `symbol_table.txt` and
the `.data` / `.code` section (download it as `out.s` for EduMIPS64).

## Files

```
index.html        the IDE (editor, terminal, symbol table, assembly tabs)
api/compile.php   POST endpoint: {"code": "..."}  ->  stdout, stderr, exit code, symbol table, assembly
api/_eecy.php     the EECy compiler, ported from l.l, y.y and the .c files to PHP
cli.php           run the PHP compiler from a terminal: php cli.php < input.txt
vercel.json       tells Vercel to run api/compile.php with the PHP runtime
```

## Run it on your computer

Needs PHP 8 (XAMPP's PHP works too).

```
cd eecy-ide
php -S localhost:8000
```

Open http://localhost:8000

## Deploy to Vercel

1. Push this folder to a GitHub repository.
2. On vercel.com: **Add New → Project**, import the repository, keep **Framework Preset: Other**,
   leave the build settings empty, and click **Deploy**.

Or from a terminal with the Vercel CLI (`npm i -g vercel`):

```
cd eecy-ide
vercel          # preview deployment
vercel --prod   # production deployment
```

`vercel.json` uses the community PHP runtime `vercel-php@0.7.4` (PHP 8.3).

## How it matches eecy.exe

`api/_eecy.php` follows the C sources function by function (`gen_number`, `gen_binop`, `encoder`,
`print_symbol_table`, ...). The parser is recursive descent but runs each action at the same moment
bison does, so error messages and their line numbers are the same.

The port was checked against the real flex/bison/gcc build of the C compiler on 3,079 programs
(the sample input, hand-written edge cases such as overflow, 100+ variables, 30+ registers and
1000+ instructions, and 3,000 randomly generated valid and invalid programs). stdout, stderr,
exit code and `symbol_table.txt` were byte-for-byte identical in every case.

If you change the C compiler, make the same change in `api/_eecy.php`.
