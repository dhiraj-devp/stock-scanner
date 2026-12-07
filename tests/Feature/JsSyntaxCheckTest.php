<?php

namespace Tests\Feature;

use Tests\TestCase;

class JsSyntaxCheckTest extends TestCase
{
    public function test_app_js_has_balanced_tokens()
    {
        $code = file_get_contents(public_path('js/app.js'));
        $this->assertNotEmpty($code);

        $braces = 0;
        $parens = 0;
        $brackets = 0;
        $len = strlen($code);
        $inSingle = false;
        $inDouble = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $len; $i++) {
            $c = $code[$i];
            $next = $i + 1 < $len ? $code[$i + 1] : '';

            if ($inLineComment) {
                if ($c === "\n") $inLineComment = false;
                continue;
            }
            if ($inBlockComment) {
                if ($c === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }
            if ($inSingle) {
                if ($c === '\\') { $i++; continue; }
                if ($c === "'") $inSingle = false;
                continue;
            }
            if ($inDouble) {
                if ($c === '\\') { $i++; continue; }
                if ($c === '"') $inDouble = false;
                continue;
            }

            if ($c === '/' && $next === '/') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($c === "'") { $inSingle = true; continue; }
            if ($c === '"') { $inDouble = true; continue; }

            if ($c === '{') $braces++;
            if ($c === '}') $braces--;
            if ($c === '(') $parens++;
            if ($c === ')') $parens--;
            if ($c === '[') $brackets++;
            if ($c === ']') $brackets--;

            $this->assertGreaterThanOrEqual(0, $braces, "Negative braces at position $i");
            $this->assertGreaterThanOrEqual(0, $parens, "Negative parens at position $i");
            $this->assertGreaterThanOrEqual(0, $brackets, "Negative brackets at position $i");
        }

        $this->assertEquals(0, $braces, "Braces must balance");
        $this->assertEquals(0, $parens, "Parens must balance");
        $this->assertEquals(0, $brackets, "Brackets must balance");
    }
}
