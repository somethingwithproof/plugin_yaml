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

use PHPUnit\Framework\TestCase;
use Somethingwithproof\Yaml\Codec\YamlEmitter;
use Somethingwithproof\Yaml\Codec\YamlException;
use Somethingwithproof\Yaml\Codec\YamlParser;

/**
 * Unit tests for the pure-PHP YAML 1.2 parser and canonical emitter.
 */
final class YamlCodecTest extends TestCase {
	/**
	 * Verify scalars, nested maps, sequences, block scalars, flow containers,
	 * anchors, aliases, merge keys, and comments parse accurately.
	 *
	 * @return void
	 */
	public function testParsesFullSafeYaml12Subset(): void {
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

		$this->assertSame(500, $doc['service']['timeout']);
		$this->assertSame(5, $doc['service']['retries']);
		$this->assertTrue($doc['service']['enabled']);
		$this->assertSame(1.5, $doc['service']['ratio']);
		$this->assertSame(16, $doc['service']['hexVal']);
		$this->assertSame(8, $doc['service']['octVal']);
		$this->assertNull($doc['service']['empty']);
		$this->assertNull($doc['service']['tilde']);
		$this->assertSame("it's quoted", $doc['service']['single']);
		$this->assertSame("line1\nline2\tAB", $doc['service']['double']);
		$this->assertSame('hello', $doc['service']['inlineComment']);
		$this->assertSame(['edge', 'core', 'quoted, tag'], $doc['service']['tags']);
		$this->assertSame(['env' => 'prod', 'active' => false], $doc['service']['meta']);
		$this->assertSame("first line\nsecond line\n", $doc['service']['literalKeep']);
		$this->assertSame('no trailing newline', $doc['service']['literalStrip']);
		$this->assertSame("folded paragraph continues here\nnew paragraph\n", $doc['service']['folded']);
		$this->assertSame('alpha', $doc['service']['items'][0]['name']);
		$this->assertSame([161, 162], $doc['service']['items'][0]['ports']);
		$this->assertSame([], $doc['service']['items'][1]['ports']);
		$this->assertSame('42', $doc['service']['explicitStr']);
		$this->assertSame(99, $doc['service']['explicitInt']);
		$this->assertSame(3.25, $doc['service']['explicitFloat']);
		$this->assertTrue($doc['service']['explicitBool']);
		$this->assertNull($doc['service']['explicitNull']);
	}

	/**
	 * Verify canonical YAML emission round-trips losslessly through YamlParser.
	 *
	 * @return void
	 */
	public function testEmitterCanonicalRoundTrip(): void {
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

		$this->assertSame($data['apiVersion'], $parsed['apiVersion']);
		$this->assertSame($data['ambiguous'], $parsed['ambiguous']);
		$this->assertSame($data['nested'], $parsed['nested']);
		$this->assertSame($data['matrix'], $parsed['matrix']);
		$this->assertSame('ok', $parsed['special:key']);

		$sorted = YamlParser::parseMap(YamlEmitter::emit(['z' => 1, 'a' => 2], true));
		$this->assertSame(['a', 'z'], array_keys($sorted));
	}

	/**
	 * Verify UTF-8 BOM, empty input, sequence at same indent as mapping key, and scalar root.
	 *
	 * @return void
	 */
	public function testEdgeCasesAndBom(): void {
		$this->assertSame([], YamlParser::parse(''));
		$this->assertSame('hello', YamlParser::parse("\xEF\xBB\xBFhello"));

		$yaml = "items:\n- one\n- two\n";
		$this->assertSame(['items' => ['one', 'two']], YamlParser::parseMap($yaml));
	}

	/**
	 * Verify YamlException preserves structured lines and parseMap rejects non-map roots.
	 *
	 * @return void
	 */
	public function testParseMapRejectsSequenceRoot(): void {
		$ex = new YamlException('summary', ['line 1', 'line 2']);
		$this->assertSame(['line 1', 'line 2'], $ex->lines());

		$this->expectException(YamlException::class);
		YamlParser::parseMap("- one\n- two\n");
	}

	/**
	 * Verify float zero-fraction preservation, CRLF preservation, and control-byte escaping round-trip cleanly.
	 *
	 * @return void
	 */
	public function testEmitterPreservesFloatZeroFractionCrlfAndControlChars(): void {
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
		$this->assertStringContainsString('wholeFloat: 1.0', $emitted);
		$this->assertStringContainsString('zeroFloat: 0.0', $emitted);
		$this->assertStringContainsString('\r\n', $emitted);
		$this->assertStringContainsString('\x1B', $emitted);

		$parsed = YamlParser::parseMap($emitted);
		$this->assertSame(1.0, $parsed['wholeFloat']);
		$this->assertSame(0.0, $parsed['zeroFloat']);
		$this->assertSame(1, $parsed['wholeInt']);
		$this->assertSame("line1\r\nline2\r\n", $parsed['crlf']);
		$this->assertSame("before\rafter", $parsed['crOnly']);
		$this->assertSame("\x1B[31mred\x1B[0m", $parsed['ansiEsc']);
		$this->assertSame("\x07\x08\x7F", $parsed['controls']);
		$this->assertSame(["a\r\nb", "\x1Besc"], $parsed['listCrlf']);
		$this->assertSame("text\n\n", $parsed['multiTrail']);
		$this->assertSame("\n", $parsed['onlyLf']);
		$this->assertSame('.inf', $parsed['quotedInf']);
		$this->assertSame('.nan', $parsed['quotedNan']);

		$emittedNan = YamlEmitter::emit(NAN);
		$emittedInf = YamlEmitter::emit(INF);
		$emittedNeg = YamlEmitter::emit(-INF);
		$this->assertSame(".nan\n", $emittedNan);
		$this->assertSame(".inf\n", $emittedInf);
		$this->assertSame("-.inf\n", $emittedNeg);

		$parsedNan = YamlParser::parse($emittedNan);
		$this->assertIsFloat($parsedNan);
		$this->assertNan($parsedNan);
		$this->assertSame(INF, YamlParser::parse($emittedInf));
		$this->assertSame(-INF, YamlParser::parse($emittedNeg));
		$this->assertSame(INF, YamlParser::parse("+.inf\n"));
		$this->assertSame('.inf', YamlParser::parse('".inf"' . "\n"));

		// NUL emitted in quoted escape must still be rejected on parse.
		$withNull = YamlEmitter::emit(['bad' => "a\0b"]);
		$this->expectException(YamlException::class);
		YamlParser::parseMap($withNull);
	}

	/**
	 * Verify indented markers/directives inside block scalars, keep-chomping EOF handling,
	 * quoted merge keys, plain-scalar quotes, strict !!bool, quoted trailing garbage, and UTF-8 hex escapes.
	 *
	 * @return void
	 */
	public function testParserHandlesEdgeCasesCorrectly(): void {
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
		$this->assertSame("first\n...\n---\n%TAG !custom! tag:example.com,2026:\n%YAML 1.2\nlast\n", $blockDoc['note']);
		$this->assertSame('ok', $blockDoc['after']);

		// Quoted "<<" and '<<' must be stored as literal keys in both block and flow mappings.
		$mergeLiteral = YamlParser::parseMap("\"<<\": blockLabel\nflow: {'<<': flowLabel, \"<<\": flowOverride}\n");
		$this->assertSame('blockLabel', $mergeLiteral['<<']);
		$this->assertSame('flowOverride', $mergeLiteral['flow']['<<']);

		// Keep-chomping (|+) must not count the explode() EOF split sentinel as an extra blank line.
		$this->assertSame(['k' => "text\n"], YamlParser::parseMap("k: |+\n  text\n"));
		$this->assertSame(['k' => "text\n\n"], YamlParser::parseMap("k: |+\n  text\n\n"));
		$this->assertSame(['k' => 'text'], YamlParser::parseMap("k: |+\n  text"));

		// Apostrophes and quotes inside plain scalars must be treated as content.
		$plainQuotes = YamlParser::parseMap("list: [don't, stop, 'it''s, quoted']\nmsg: don't # note\ndon't: ok\n");
		$this->assertSame(["don't", 'stop', "it's, quoted"], $plainQuotes['list']);
		$this->assertSame("don't", $plainQuotes['msg']);
		$this->assertSame('ok', $plainQuotes["don't"]);

		// \x and \u escapes must both decode as UTF-8 Unicode code points.
		$utf8 = YamlParser::parseMap("hex: \"\\xE9\"\nuni: \"\\u00E9\"\nsnow: \"\\u2603\"\n");
		$this->assertSame('é', $utf8['hex']);
		$this->assertSame('é', $utf8['uni']);
		$this->assertSame('☃', $utf8['snow']);

		// Explicit !!bool accepts canonical spellings and rejects invalid ones.
		$bools = YamlParser::parseMap("a: !!bool true\nb: !!bool \"false\"\nc: !!bool \"0\"\nd: !!bool 1\n");
		$this->assertTrue($bools['a']);
		$this->assertFalse($bools['b']);
		$this->assertFalse($bools['c']);
		$this->assertTrue($bools['d']);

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
				$this->assertNotEmpty($e->getMessage());
			}
		}
	}
}
