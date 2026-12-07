<?php
/*
 * EECy compiler, PHP port.
 *
 * This is a line-by-line port of the C/flex/bison compiler:
 *   l.l               -> EECyCompiler::lex()
 *   y.y               -> EECyCompiler::parse*()  (recursive descent, same order of actions)
 *   symbol_table.c    -> addSymbol(), findSymbol(), symbolTableText()
 *   error_checker.c   -> compileError(), checkDeclared(), checkNotDeclared()
 *   code_generator.c  -> gen*(), encoder(), iType(), rType()
 *
 * It produces the same stdout, stderr, symbol_table.txt and exit code as
 * eecy.exe for the same input, so the web IDE behaves like running it in cmd.
 *
 * Files starting with "_" inside api/ are not turned into Vercel endpoints.
 */

final class EECyExit extends Exception {}   // stands in for exit(1) / return 1

final class EECyCompiler
{
    const MAX_SYSMS = 100;
    const MAX_NAME  = 50;
    const MAX_TEXT  = 100;
    const MAX_CODE  = 1000;

    const T_SEISU = 0;
    const T_MOJI = 1;
    const T_MOJIRETSU = 2;

    const OP_DADDIU = '011001';
    const OP_LUI    = '001111';
    const OP_ORI    = '001101';
    const OP_LD     = '110111';
    const OP_SD     = '111111';
    const FN_DADDU  = '101101';
    const FN_DSUBU  = '101111';
    const FN_DMUL   = '011100';
    const FN_DDIV   = '011110';
    const FN_SYSCALL = '001100';

    /* ---------- state ---------- */
    private $src;
    private $len;
    private $pos = 0;
    private $yylineno = 1;
    private $lookahead = null;

    private $table = [];          // list of Symbol objects (stdClass)
    private $nextOffset = 0;
    private $nextReg = 1;
    private $codeLines = [];

    private $chunks = [];         // [['out'|'err', text], ...] in the order they were printed

    public function __construct($source)
    {
        $this->src = (string)$source;
        $this->len = strlen($this->src);
    }

    /**
     * Compiles the program like `eecy.exe < input.txt`.
     * Returns: exitCode, chunks (stdout/stderr in print order), stdout, stderr,
     *          symbolTable (contents of symbol_table.txt, or null if not written),
     *          assembly (.data + .code part only, or null).
     */
    public static function run($source)
    {
        $c = new self($source);
        $exit = 0;
        $symbolTable = null;
        $assembly = null;
        try {
            $c->parseProgram();                 // yyparse()
            $assembly = $c->genFinish();        // gen_finish()
            $symbolTable = $c->symbolTableText();
        } catch (EECyExit $e) {
            $exit = 1;
        }
        $stdout = '';
        $stderr = '';
        foreach ($c->chunks as $ch) {
            if ($ch[0] === 'err') $stderr .= $ch[1]; else $stdout .= $ch[1];
        }
        return [
            'exitCode'    => $exit,
            'chunks'      => $c->chunks,
            'stdout'      => $stdout,
            'stderr'      => $stderr,
            'symbolTable' => $symbolTable,
            'assembly'    => $assembly,
        ];
    }

    private function out($s) { $this->chunks[] = ['out', $s]; }
    private function err($s) { $this->chunks[] = ['err', $s]; }

    /* =====================================================================
     * error_checker.c
     * ===================================================================== */

    private function compileError($message, $name)
    {
        $this->err(sprintf("Line %d: %s '%s'\n", $this->yylineno, $message, $name));
        throw new EECyExit();
    }

    private function yyerror($s)
    {
        $this->err(sprintf("Error: %s at line %d\n", $s, $this->yylineno));
        throw new EECyExit();
    }

    private function checkDeclared($name)
    {
        $s = $this->findSymbol($name);
        if ($s === null) $this->compileError('undeclared variable', $name);
        return $s;
    }

    private function checkNotDeclared($name)
    {
        if ($this->findSymbol($name) !== null) $this->compileError('variable already declared', $name);
        if (count($this->table) == self::MAX_SYSMS) $this->compileError('symbol table overflow, cannot add symbol', $name);
    }

    /* =====================================================================
     * symbol_table.c
     * ===================================================================== */

    private function takeOffset($bytes)
    {
        $start = $this->nextOffset;
        $this->nextOffset += intdiv($bytes + 7, 8) * 8;
        return $start;
    }

    private function findSymbol($name)
    {
        foreach ($this->table as $s) {
            if ($s->name === $name) return $s;
        }
        return null;
    }

    private function addSymbol($name, $type)
    {
        $s = new stdClass();
        $s->name = $name;
        $s->type = $type;
        $s->int_val = 0;
        $s->text = '';
        $s->reg = 0;
        $s->offset = -1;
        if ($type == self::T_SEISU) $s->offset = $this->takeOffset(8);
        $this->table[] = $s;
        return $s;
    }

    public function symbolTableText()
    {
        $names = ['seisu', 'moji', 'mojiretsu'];
        $o = sprintf("%-10s %-10s %-10s %-10s\n", 'Name', 'Type', 'Value', 'Offset');
        foreach ($this->table as $s) {
            $o .= sprintf('%-10s %-10s ', $s->name, $names[$s->type]);
            if ($s->type == self::T_SEISU) {
                $o .= sprintf('%-10d ', $s->int_val);
            } elseif ($s->type == self::T_MOJI) {
                $o .= "'" . chr($s->int_val & 0xFF) . "'" . str_repeat(' ', 17) . ' ';
            } else {
                $pad = 18 - strlen($s->text);
                if ($pad < 0) $pad = 0;
                $o .= '"' . $s->text . '"' . str_repeat(' ', $pad) . ' ';
            }
            $o .= sprintf("%d\n", $s->offset);
        }
        return $o;
    }

    /* =====================================================================
     * l.l  (flex scanner: longest match, first rule wins on ties)
     * ===================================================================== */

    const EOF = 'EOF';

    private function lex()
    {
        static $keywords = ['seisu' => 'SEISU', 'moji' => 'MOJI', 'mojiretsu' => 'MOJIRETSU', 'insatsu' => 'INSATSU'];
        static $ops = ['+' => 'PLUS', '-' => 'MINUS', '*' => 'MUL', '/' => 'DIV', '?' => 'ASSIGNMENT',
                       '(' => 'LEFT_PAREN', ')' => 'RIGHT_PAREN', ',' => 'COMMA', '!' => 'TERMINATOR'];

        while (true) {
            if ($this->pos >= $this->len) return [self::EOF, null];
            $c = $this->src[$this->pos];

            /* [ \t\r\n]+  ignore whitespace */
            $n = strspn($this->src, " \t\r\n", $this->pos);
            if ($n > 0) {
                $this->yylineno += substr_count($this->src, "\n", $this->pos, $n);
                $this->pos += $n;
                continue;
            }

            /* keywords, then [a-zA-Z][a-zA-Z0-9]* */
            if (preg_match('/\G[a-zA-Z][a-zA-Z0-9]*/', $this->src, $m, 0, $this->pos)) {
                $text = $m[0];
                $this->pos += strlen($text);
                if (isset($keywords[$text])) return [$keywords[$text], null];
                if (strlen($text) >= self::MAX_NAME) $this->compileError('identifier too long', $text);
                return ['IDENTIFIER', $text];
            }

            /* [0-9]+ */
            if (preg_match('/\G[0-9]+/', $this->src, $m, 0, $this->pos)) {
                $text = $m[0];
                $this->pos += strlen($text);
                $l = strlen($text);
                if ($l > 10 || ($l == 10 && strcmp($text, '2147483647') > 0)) $this->compileError('number too large', $text);
                return ['NUMBER', (int)$text];
            }

            /* \"([^"\\\n]|\\.)*\"   and the unterminated-string rule */
            if ($c === '"') {
                preg_match('/\G"(?:[^"\\\\\n]|\\\\[^\n])*/', $this->src, $m, 0, $this->pos);
                $text = $m[0];
                $end = $this->pos + strlen($text);
                if ($end < $this->len && $this->src[$end] === '"') {
                    $text .= '"';
                    $this->pos = $end + 1;
                    return ['STRING', $text];
                }
                $this->pos = $end;
                $this->compileError('unterminated string', $text);
            }

            if (isset($ops[$c])) {
                $this->pos++;
                return [$ops[$c], null];
            }

            /* . */
            $this->pos++;
            $this->compileError('invalid character', $c);
        }
    }

    /* =====================================================================
     * y.y  (grammar, written as recursive descent; actions run at the same
     *       moments bison runs them, so error messages and line numbers match)
     * ===================================================================== */

    private function peek()
    {
        if ($this->lookahead === null) $this->lookahead = $this->lex();
        return $this->lookahead[0];
    }

    private function take()
    {
        $this->peek();
        $t = $this->lookahead;
        $this->lookahead = null;
        return $t;
    }

    private function expect($type)
    {
        if ($this->peek() !== $type) $this->yyerror('syntax error');
        return $this->take();
    }

    /* program: statement_list ;  statement_list: statement | statement statement_list */
    public function parseProgram()
    {
        do {
            $this->parseStatement();
        } while ($this->peek() !== self::EOF);
    }

    /* statement: declaration TERMINATOR | assigned TERMINATOR | print TERMINATOR */
    private function parseStatement()
    {
        $t = $this->peek();

        if ($t === 'SEISU' || $t === 'MOJI' || $t === 'MOJIRETSU') {
            /* declaration: type IDENTIFIER | type IDENTIFIER ASSIGNMENT val */
            $this->take();
            $type = $t === 'SEISU' ? self::T_SEISU : ($t === 'MOJI' ? self::T_MOJI : self::T_MOJIRETSU);
            $name = $this->expect('IDENTIFIER')[1];
            if ($this->peek() === 'ASSIGNMENT') {
                $this->take();
                $v = $this->parseVal();
                $this->genDec($name, $type);
                $this->genAssign($name, $v);
            } else {
                $this->genDec($name, $type);
            }
        } elseif ($t === 'IDENTIFIER') {
            /* assigned: IDENTIFIER ASSIGNMENT val */
            $name = $this->take()[1];
            $this->expect('ASSIGNMENT');
            $v = $this->parseVal();
            $this->genAssign($name, $v);
        } elseif ($t === 'INSATSU') {
            /* print: INSATSU ( STRING ) | INSATSU ( IDENTIFIER ) */
            $this->take();
            $this->expect('LEFT_PAREN');
            $a = $this->peek();
            if ($a === 'STRING') {
                $lit = $this->take()[1];
                $this->expect('RIGHT_PAREN');
                $this->genPrintString($lit);
            } elseif ($a === 'IDENTIFIER') {
                $name = $this->take()[1];
                $this->expect('RIGHT_PAREN');
                $this->genPrintVar($name);
            } else {
                $this->yyerror('syntax error');
            }
        } else {
            $this->yyerror('syntax error');
        }

        $this->expect('TERMINATOR');
        $this->genEndStatement();
    }

    /* val: expr | STRING */
    private function parseVal()
    {
        if ($this->peek() === 'STRING') return $this->genString($this->take()[1]);
        return $this->parseExpr();
    }

    /* expr: expr PLUS term | expr MINUS term | term */
    private function parseExpr()
    {
        $left = $this->parseTerm();
        while (($t = $this->peek()) === 'PLUS' || $t === 'MINUS') {
            $this->take();
            $right = $this->parseTerm();
            $left = $this->genBinop($t === 'PLUS' ? '+' : '-', $left, $right);
        }
        return $left;
    }

    /* term: term MUL factor | term DIV factor | factor */
    private function parseTerm()
    {
        $left = $this->parseFactor();
        while (($t = $this->peek()) === 'MUL' || $t === 'DIV') {
            $this->take();
            $right = $this->parseFactor();
            $left = $this->genBinop($t === 'MUL' ? '*' : '/', $left, $right);
        }
        return $left;
    }

    /* factor: ( expr ) | MINUS factor | IDENTIFIER | NUMBER */
    private function parseFactor()
    {
        $t = $this->peek();
        if ($t === 'LEFT_PAREN') {
            $this->take();
            $e = $this->parseExpr();
            $this->expect('RIGHT_PAREN');
            return $e;
        }
        if ($t === 'MINUS') {
            $this->take();
            $f = $this->parseFactor();
            return $this->genUnop('-', $f);
        }
        if ($t === 'IDENTIFIER') return $this->genIdentifier($this->take()[1]);
        if ($t === 'NUMBER') return $this->genNumber($this->take()[1]);
        $this->yyerror('syntax error');
    }

    /* =====================================================================
     * code_generator.c
     * ===================================================================== */

    private static function toDecimal($b)
    {
        $value = 0;
        for ($i = 0; $i < strlen($b); $i++) {
            $value = $value * 2;
            if ($b[$i] === '1') $value = $value + 1;
        }
        return $value;
    }

    private static function toBinary($value, $block)
    {
        $out = str_repeat('0', $block);
        for ($i = $block - 1; $i >= 0; $i--) {
            $out[$i] = ($value % 2 == 1) ? '1' : '0';
            $value = intdiv($value, 2);
        }
        return $out;
    }

    private function encoder($text, $values, $blocks)
    {
        if (count($this->codeLines) == self::MAX_CODE) $this->compileError('program too long', $text);

        $allBits = '';
        foreach ($values as $i => $v) $allBits .= self::toBinary($v, $blocks[$i]);

        $digits = '0123456789ABCDEF';
        $hex = '';
        for ($i = 0; $i < 8; $i++) {
            $group = 0;
            for ($j = 0; $j < 4; $j++) $group = $group * 2 + (ord($allBits[$i * 4 + $j]) - 48);
            $hex .= $digits[$group];
        }
        $this->codeLines[] = sprintf('%-22s ; %s  %s', $text, $allBits, $hex);
    }

    private function iType($text, $opcode, $rs, $rt, $imm)
    {
        $this->encoder($text, [self::toDecimal($opcode), $rs, $rt, $imm], [6, 5, 5, 16]);
    }

    private function rType($text, $rs, $rt, $rd, $sa, $func)
    {
        $this->encoder($text, [0, $rs, $rt, $rd, $sa, self::toDecimal($func)], [6, 5, 5, 5, 5, 6]);
    }

    private function forSyscall($code)
    {
        $this->encoder(sprintf('syscall %d', $code), [0, $code, self::toDecimal(self::FN_SYSCALL)], [6, 20, 6]);
    }

    private function newReg()
    {
        $reg = $this->nextReg;
        if ($reg > 30) $this->compileError('out of registers', 'r30');
        $this->nextReg++;
        return $reg;
    }

    private function genEndStatement()
    {
        $this->nextReg = 1;
        foreach ($this->table as $s) $s->reg = 0;
    }

    /* prints a string, turning \n and \t into a real new line and tab */
    private function printText($text)
    {
        $o = '';
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $next = $i + 1 < $n ? $text[$i + 1] : '';
            if ($text[$i] === '\\' && $next === 'n') { $o .= "\n"; $i++; }
            elseif ($text[$i] === '\\' && $next === 't') { $o .= "\t"; $i++; }
            elseif ($text[$i] === '\\' && $next !== '') { $o .= $next; $i++; }
            else $o .= $text[$i];
        }
        $this->out($o . "\n");
    }

    private function genDec($name, $type)
    {
        $this->checkNotDeclared($name);
        $this->addSymbol($name, $type);
    }

    private static function operand($reg, $val, $type, $text)
    {
        return ['reg' => $reg, 'val' => $val, 'type' => $type, 'text' => $text];
    }

    private function genNumber($n)
    {
        $reg = $this->newReg();
        if ($n <= 32767) {
            $this->iType(sprintf('daddiu r%d, r0, %d', $reg, $n), self::OP_DADDIU, 0, $reg, $n);
        } else {
            /* too big for daddiu: load the upper 16 bits, then the lower 16 bits */
            $this->iType(sprintf('lui r%d, %d', $reg, intdiv($n, 65536)), self::OP_LUI, 0, $reg, intdiv($n, 65536));
            $this->iType(sprintf('ori r%d, r%d, %d', $reg, $reg, $n % 65536), self::OP_ORI, $reg, $reg, $n % 65536);
        }
        return self::operand($reg, $n, self::T_SEISU, '');
    }

    private function genIdentifier($name)
    {
        $s = $this->checkDeclared($name);
        $o = self::operand(0, $s->int_val, $s->type, '');
        if ($s->type == self::T_SEISU) {
            if ($s->reg != 0) {
                $o['reg'] = $s->reg;
            } else {
                $o['reg'] = $this->newReg();
                $this->iType(sprintf('ld r%d, %s(r0)', $o['reg'], $name), self::OP_LD, 0, $o['reg'], $s->offset);
                $s->reg = $o['reg'];
            }
        } elseif ($s->type == self::T_MOJI) {
            $o['text'] = ($s->int_val & 0xFF) === 0 ? '' : chr($s->int_val & 0xFF);
        } else {
            $o['text'] = $s->text;
        }
        return $o;
    }

    private function genString($literal)
    {
        $len = strlen($literal) - 2;          /* without the quotes */
        if ($len >= self::MAX_TEXT) $this->compileError('string too long', $literal);
        return self::operand(0, 0, self::T_MOJIRETSU, substr($literal, 1, $len));
    }

    private function genBinop($op, $a, $b)
    {
        if ($a['type'] != self::T_SEISU || $b['type'] != self::T_SEISU)
            $this->compileError('arithmetic only works on', 'seisu');
        $reg = $this->newReg();

        if ($op === '+') {
            $result = $a['val'] + $b['val'];
            $this->rType(sprintf('daddu r%d, r%d, r%d', $reg, $a['reg'], $b['reg']), $a['reg'], $b['reg'], $reg, 0, self::FN_DADDU);
        } elseif ($op === '-') {
            $result = $a['val'] - $b['val'];
            $this->rType(sprintf('dsubu r%d, r%d, r%d', $reg, $a['reg'], $b['reg']), $a['reg'], $b['reg'], $reg, 0, self::FN_DSUBU);
        } elseif ($op === '*') {
            $result = $a['val'] * $b['val'];
            $this->rType(sprintf('dmul r%d, r%d, r%d', $reg, $a['reg'], $b['reg']), $a['reg'], $b['reg'], $reg, 2, self::FN_DMUL);
        } else {
            if ($b['val'] == 0) $this->compileError('division by zero in', '/');
            $result = intdiv($a['val'], $b['val']);
            $this->rType(sprintf('ddiv r%d, r%d, r%d', $reg, $a['reg'], $b['reg']), $a['reg'], $b['reg'], $reg, 2, self::FN_DDIV);
        }

        if ($result > 2147483647 || $result < -2147483647 - 1)
            $this->compileError('number too large, result of', 'seisu arithmetic');
        return self::operand($reg, $result, self::T_SEISU, '');
    }

    private function genUnop($op, $a)
    {
        $this->compileError('negative numbers are not supported:', '-');
    }

    private function genAssign($name, $v)
    {
        $s = $this->checkDeclared($name);

        if ($s->type == self::T_SEISU) {
            if ($v['type'] != self::T_SEISU) $this->compileError('seisu needs a number:', $name);
            $s->int_val = $v['val'];
            $this->iType(sprintf('sd r%d, %s(r0)', $v['reg'], $name), self::OP_SD, 0, $v['reg'], $s->offset);
            $s->reg = $v['reg'];
            return;
        }

        if ($v['type'] == self::T_SEISU) $this->compileError('needs a "string" value:', $name);
        if ($s->type == self::T_MOJI) {
            if (strlen($v['text']) != 1) $this->compileError('moji needs exactly one character:', $name);
            $code = ord($v['text'][0]);
            $s->int_val = $code > 127 ? $code - 256 : $code;   /* char is signed in C */
        } else {
            $s->text = $v['text'];
        }
    }

    private function genPrintString($literal)
    {
        $o = $this->genString($literal);
        $this->printText($o['text']);
    }

    private function genPrintVar($name)
    {
        $s = $this->checkDeclared($name);
        if ($s->type == self::T_SEISU) {
            $reg = $this->newReg();
            $this->iType(sprintf('ld r%d, %s(r0)', $reg, $name), self::OP_LD, 0, $reg, $s->offset);
            $this->out(sprintf("%d\n", $s->int_val));
        } elseif ($s->type == self::T_MOJI) {
            $this->out(chr($s->int_val & 0xFF) . "\n");
        } else {
            $this->printText($s->text);
        }
    }

    /* prints .data and .code; returns them as a string too (for the .s download) */
    public function genFinish()
    {
        $this->forSyscall(0);

        $asm = "\n.data\n";
        foreach ($this->table as $s) {
            if ($s->type == self::T_SEISU) $asm .= $s->name . ": .dword\n";
        }
        $asm .= "\n.code\n";
        foreach ($this->codeLines as $line) $asm .= $line . "\n";

        $this->chunks[] = ['asm', $asm];
        return ltrim($asm, "\n");
    }
}
