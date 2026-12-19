<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_yaml, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_yaml
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

declare(strict_types=1);

namespace Somethingwithproof\Yaml\Tests\Unit;

use Somethingwithproof\Yaml\Codec\YamlEmitter;
use Somethingwithproof\Yaml\Codec\YamlException;
use Somethingwithproof\Yaml\Codec\YamlParser;

/**
 * Unit tests for the pure-PHP YAML 1.2 parser and canonical emitter.
 */

it('parses full safe yaml12 subset', function () {
		$yaml = <<<'YAML'
%YAML 1.2
---
# Top-level comment
defaults: &def
  timeout: 500
  retries: 3
  enabled: true
  ratio: 1.5
  hexVal: 0x10
  octVal: 0o10
  empty: null
  tilde: ~
  single: 'it''s quoted'
  double: "line1\nline2\t\x41\u0042"
  inlineComment: hello # trailing comment

service:
  <<: *def
  retries: 5
  tags: [edge, core, "quoted, tag"]
  meta: {env: prod, active: false}
  literalKeep: |
    first line
    second line
  literalStrip: |-
    no trailing newline
  folded: >
    folded paragraph
    continues here

    new paragraph
  items:
    - name: alpha
      ports:
        - 161
        - 162
    - name: beta
      ports: []
  explicitStr: !!str 42
  explicitInt: !!int "99"
  explicitFloat: !!float "3.25"
  explicitBool: !!bool "true"
  explicitNull: !!null "ignored"
...
YAML;

		$doc = YamlParser::parseMap($yaml);

		expect($doc['service']['timeout'])->toBe(500);
		expect($doc['service']['retries'])->toBe(5);
		expect($doc['service']['enabled'])->toBeTrue();
		expect($doc['service']['ratio'])->toBe(1.5);
		expect($doc['service']['hexVal'])->toBe(16);
		expect($doc['service']['octVal'])->toBe(8);
		expect($doc['service']['empty'])->toBeNull();
		expect($doc['service']['tilde'])->toBeNull();
		expect($doc['service']['single'])->toBe("it's quoted");
		expect($doc['service']['double'])->toBe("line1\nline2\tAB");
		expect($doc['service']['inlineComment'])->toBe('hello');
		expect($doc['service']['tags'])->toBe(['edge', 'core', 'quoted, tag']);
		expect($doc['service']['meta'])->toBe(['env' => 'prod', 'active' => false]);
		expect($doc['service']['literalKeep'])->toBe("first line\nsecond line\n");
		expect($doc['service']['literalStrip'])->toBe('no trailing newline');
		expect($doc['service']['folded'])->toBe("folded paragraph continues here\nnew paragraph\n");
		expect($doc['service']['items'][0]['name'])->toBe('alpha');
		expect($doc['service']['items'][0]['ports'])->toBe([161, 162]);
		expect($doc['service']['items'][1]['ports'])->toBe([]);
		expect($doc['service']['explicitStr'])->toBe('42');
		expect($doc['service']['explicitInt'])->toBe(99);
		expect($doc['service']['explicitFloat'])->toBe(3.25);
		expect($doc['service']['explicitBool'])->toBeTrue();
		expect($doc['service']['explicitNull'])->toBeNull();
	});

it('emitter canonical round trip', function () {
		$data = [
			'apiVersion' => 'cacti.yaml/v1',
			'ambiguous'  => ['yes', 'no', 'true', 'null', '123', '0x10', 'leading space ', 'has: colon', "multi\nline\n", "no\ntrail"],
			'nested'     => [
				['name' => 'item1', 'active' => true, 'count' => 7, 'score' => 2.5, 'note' => null],
				['name' => 'item2', 'empty' => []],
			],
			'matrix' => [[1, 2], [3, 4]],
			'special:key' => 'ok',
		];

		$emitted = YamlEmitter::emit($data, false);
		$parsed  = YamlParser::parseMap($emitted);

		expect($parsed['apiVersion'])->toBe($data['apiVersion']);
		expect($parsed['ambiguous'])->toBe($data['ambiguous']);
		expect($parsed['nested'])->toBe($data['nested']);
		expect($parsed['matrix'])->toBe($data['matrix']);
		expect($parsed['special:key'])->toBe('ok');

		$sorted = YamlParser::parseMap(YamlEmitter::emit(['z' => 1, 'a' => 2], true));
		expect(array_keys($sorted))->toBe(['a', 'z']);
	});

it('edge cases and bom', function () {
		expect(YamlParser::parse(''))->toBe([]);
		expect(YamlParser::parse("\xEF\xBB\xBFhello"))->toBe('hello');

		$yaml = "items:\n- one\n- two\n";
		expect(YamlParser::parseMap($yaml))->toBe(['items' => ['one', 'two']]);
	});

it('parse map rejects sequence root', function () {
		$ex = new YamlException('summary', ['line 1', 'line 2']);
		expect($ex->lines())->toBe(['line 1', 'line 2']);

		expect(static function (): void {
			YamlParser::parseMap("- one\n- two\n");
		})->toThrow(YamlException::class);
	});

it('emitter preserves float zero fraction crlf and control chars', function () {
		$data = [
			'wholeFloat' => 1.0,
			'zeroFloat'  => 0.0,
			'wholeInt'   => 1,
			'crlf'       => "line1\r\nline2\r\n",
			'crOnly'     => "before\rafter",
			'ansiEsc'    => "\x1B[31mred\x1B[0m",
			'controls'   => "\x07\x08\x7F",
			'listCrlf'   => ["a\r\nb", "\x1Besc"],
			'multiTrail' => "text\n\n",
			'onlyLf'     => "\n",
			'quotedInf'  => '.inf',
			'quotedNan'  => '.nan',
		];

		$emitted = YamlEmitter::emit($data, false);
		expect($emitted)->toContain('wholeFloat: 1.0');
		expect($emitted)->toContain('zeroFloat: 0.0');
		expect($emitted)->toContain('\r\n');
		expect($emitted)->toContain('\x1B');

		$parsed = YamlParser::parseMap($emitted);
		expect($parsed['wholeFloat'])->toBe(1.0);
		expect($parsed['zeroFloat'])->toBe(0.0);
		expect($parsed['wholeInt'])->toBe(1);
		expect($parsed['crlf'])->toBe("line1\r\nline2\r\n");
		expect($parsed['crOnly'])->toBe("before\rafter");
		expect($parsed['ansiEsc'])->toBe("\x1B[31mred\x1B[0m");
		expect($parsed['controls'])->toBe("\x07\x08\x7F");
		expect($parsed['listCrlf'])->toBe(["a\r\nb", "\x1Besc"]);
		expect($parsed['multiTrail'])->toBe("text\n\n");
		expect($parsed['onlyLf'])->toBe("\n");
		expect($parsed['quotedInf'])->toBe('.inf');
		expect($parsed['quotedNan'])->toBe('.nan');

		$emittedNan = YamlEmitter::emit(NAN);
		$emittedInf = YamlEmitter::emit(INF);
		$emittedNeg = YamlEmitter::emit(-INF);
		expect($emittedNan)->toBe(".nan\n");
		expect($emittedInf)->toBe(".inf\n");
		expect($emittedNeg)->toBe("-.inf\n");

		$parsedNan = YamlParser::parse($emittedNan);
		expect($parsedNan)->toBeFloat();
		expect(is_nan($parsedNan))->toBeTrue();
		expect(YamlParser::parse($emittedInf))->toBe(INF);
		expect(YamlParser::parse($emittedNeg))->toBe(-INF);
		expect(YamlParser::parse("+.inf\n"))->toBe(INF);
		expect(YamlParser::parse('".inf"' . "\n"))->toBe('.inf');

		// NUL emitted in quoted escape must still be rejected on parse.
		$withNull = YamlEmitter::emit(['bad' => "a\0b"]);
		expect(static function () use ($withNull): void {
			YamlParser::parseMap($withNull);
		})->toThrow(YamlException::class);
	});

it('parser handles edge cases correctly', function () {
		// Indented ..., ---, and %TAG inside a literal block must remain block content.
		$blockYaml = <<<'YAML'
note: |
  first
  ...
  ---
  %TAG !custom! tag:example.com,2026:
  %YAML 1.2
  last
after: ok
YAML;
		$blockDoc = YamlParser::parseMap($blockYaml . "\n");
		expect($blockDoc['note'])->toBe("first\n...\n---\n%TAG !custom! tag:example.com,2026:\n%YAML 1.2\nlast\n");
		expect($blockDoc['after'])->toBe('ok');

		// Quoted "<<" and '<<' must be stored as literal keys in both block and flow mappings.
		$mergeLiteral = YamlParser::parseMap("\"<<\": blockLabel\nflow: {'<<': flowLabel, \"<<\": flowOverride}\n");
		expect($mergeLiteral['<<'])->toBe('blockLabel');
		expect($mergeLiteral['flow']['<<'])->toBe('flowOverride');

		// Keep-chomping (|+) must not count the explode() EOF split sentinel as an extra blank line.
		expect(YamlParser::parseMap("k: |+\n  text\n"))->toBe(['k' => "text\n"]);
		expect(YamlParser::parseMap("k: |+\n  text\n\n"))->toBe(['k' => "text\n\n"]);
		expect(YamlParser::parseMap("k: |+\n  text"))->toBe(['k' => 'text']);

		// Apostrophes and quotes inside plain scalars must be treated as content.
		$plainQuotes = YamlParser::parseMap("list: [don't, stop, 'it''s, quoted']\nmsg: don't # note\ndon't: ok\n");
		expect($plainQuotes['list'])->toBe(["don't", 'stop', "it's, quoted"]);
		expect($plainQuotes['msg'])->toBe("don't");
		expect($plainQuotes["don't"])->toBe('ok');

		// \x and \u escapes must both decode as UTF-8 Unicode code points.
		$utf8 = YamlParser::parseMap("hex: \"\\xE9\"\nuni: \"\\u00E9\"\nsnow: \"\\u2603\"\n");
		expect($utf8['hex'])->toBe('é');
		expect($utf8['uni'])->toBe('é');
		expect($utf8['snow'])->toBe('☃');

		// Explicit !!bool accepts canonical spellings and rejects invalid ones.
		$bools = YamlParser::parseMap("a: !!bool true\nb: !!bool \"false\"\nc: !!bool \"0\"\nd: !!bool 1\n");
		expect($bools['a'])->toBeTrue();
		expect($bools['b'])->toBeFalse();
		expect($bools['c'])->toBeFalse();
		expect($bools['d'])->toBeTrue();

		foreach ([
			'flag: !!bool maybe',
			'flag: !!bool 2',
			'k: "one" "two"',
			'k: "one\n" "two"',
			'k: "one\"two" "three"',
			"k: 'one' 'two'",
			'bad: "\uD800"',
			'bad: "\x00"',
			"key: val\n%TAG !custom! tag:evil.example,2026:",
			"key: val\n%YAML 1.2",
		] as $invalid) {
			try {
				YamlParser::parseMap($invalid . "\n");
				$this->fail('Expected YamlException for: ' . $invalid);
			} catch (YamlException $e) {
				expect($e->getMessage())->not->toBeEmpty();
			}
		}
	});
