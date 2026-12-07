<?php
/*
 * Command-line version of the PHP port, used like eecy.exe:
 *     php cli.php < input.txt
 * Writes symbol_table.txt in the current folder on success.
 */
require __DIR__ . '/api/_eecy.php';

$r = EECyCompiler::run(stream_get_contents(STDIN));
foreach ($r['chunks'] as $c) {
    fwrite($c[0] === 'out' ? STDOUT : STDERR, $c[1]);
}
if ($r['symbolTable'] !== null) {
    file_put_contents('symbol_table.txt', $r['symbolTable']);
}
exit($r['exitCode']);
