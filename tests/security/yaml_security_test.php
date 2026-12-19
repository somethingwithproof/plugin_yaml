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

namespace Somethingwithproof\Yaml\Tests\Security;

use Somethingwithproof\Yaml\Codec\YamlException;
use Somethingwithproof\Yaml\Codec\YamlParser;
use Somethingwithproof\Yaml\Merge\PlaceholderParser;
use Somethingwithproof\Yaml\Query\DataQueryCompiler;
use Somethingwithproof\Yaml\Query\DataQueryValidator;
use Somethingwithproof\Yaml\Security\PathGuard;
use Somethingwithproof\Yaml\Template\TemplateDecompiler;

/**
 * Adversarial security tests covering YAML deserialization tags, billion-laughs
 * alias bombs, resource limits, XXE/DTD rejection, symlink/traversal defense,
 * and secret redaction.
 */

it('rejects executable and php object tags', function () {
		$payloads = [
			"payload: !php/object 'O:8:\"stdClass\":0:{}'",
			"payload: !!php/object 'O:8:\"stdClass\":0:{}'",
			"payload: !ruby/object:Gem::Installer {}",
			"%TAG !custom! tag:evil.example,2026:\nkey: val\n",
		];

		foreach ($payloads as $payload) {
			try {
				YamlParser::parse($payload);
				$this->fail('Expected YamlException for payload: ' . $payload);
			} catch (YamlException $e) {
				expect($e->getMessage())->not->toBeEmpty();
			}
		}
	});

it('rejects billion laughs alias bomb', function () {
		$bomb = <<<'YAML'
a: &a ["lol", "lol", "lol", "lol", "lol", "lol", "lol", "lol", "lol"]
b: &b [*a, *a, *a, *a, *a, *a, *a, *a, *a]
c: &c [*b, *b, *b, *b, *b, *b, *b, *b, *b]
d: &d [*c, *c, *c, *c, *c, *c, *c, *c, *c]
YAML;

		expect(static function () use ($bomb): void {
			YamlParser::parse($bomb);
		})->toThrow(YamlException::class, '/alias expansion/i');
	});

it('enforces resource bounds and control guards', function () {
		$smallParser = new YamlParser(maxBytes: 64, maxDepth: 4, maxKeys: 5);

		try {
			$smallParser->parseDocument(str_repeat('a: 1' . "\n", 20));
			$this->fail('Expected maxBytes rejection.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('maximum size');
		}

		try {
			$smallParser->parseDocument("a:\n  b:\n    c:\n      d:\n        e:\n          f: 1\n");
			$this->fail('Expected maxDepth rejection.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('nesting depth');
		}

		try {
			$smallParser->parseDocument("k1: 1\nk2: 2\nk3: 3\nk4: 4\nk5: 5\nk6: 6\n");
			$this->fail('Expected maxKeys rejection.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('mapping key limit');
		}

		try {
			YamlParser::parse("key: val\0ue");
			$this->fail('Expected null byte rejection.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('null bytes');
		}

		try {
			YamlParser::parse("key:\n\tchild: 1\n");
			$this->fail('Expected tab indentation rejection.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('tabs');
		}
	});

it('rejects xxe and doctype in xml', function () {
		$xxe = '<?xml version="1.0"?><!DOCTYPE cacti [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><cacti>&xxe;</cacti>';

		try {
			TemplateDecompiler::decompile($xxe);
			$this->fail('Expected TemplateDecompiler to reject DOCTYPE/ENTITY.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('DOCTYPE');
		}

		$dqXxe = '<?xml version="1.0"?><!DOCTYPE interface [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><interface/>';

		try {
			DataQueryCompiler::decompile($dqXxe);
			$this->fail('Expected DataQueryCompiler to reject DOCTYPE/ENTITY.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('DOCTYPE');
		}
	});

it('path guard refuses symlinks traversal and unapproved outputs', function () {
		$tmp = sys_get_temp_dir() . '/plugin_yaml_sec_' . bin2hex(random_bytes(4));
		mkdir($tmp . '/sub', 0750, true);
		file_put_contents($tmp . '/real.yaml', "a: 1\n");
		symlink($tmp . '/real.yaml', $tmp . '/sub/link.yaml');

		try {
			try {
				PathGuard::resolveConfined('../etc/passwd', $tmp);
				$this->fail('Expected traversal rejection.');
			} catch (YamlException $e) {
				expect($e->getMessage())->toContain('traversal');
			}

			try {
				PathGuard::resolveConfined('sub/link.yaml', $tmp);
				$this->fail('Expected symlink rejection.');
			} catch (YamlException $e) {
				expect($e->getMessage())->toContain('symlink');
			}

			try {
				PathGuard::validateQueryOutputPath('plugins/yaml/evil.xml');
				$this->fail('Expected query output allowlist rejection.');
			} catch (YamlException $e) {
				expect($e->getMessage())->toContain('must reside directly');
			}

			expect(PathGuard::validateQueryOutputPath('resource/snmp_queries/custom_if.xml'))->toBe('resource/snmp_queries/custom_if.xml');
		} finally {
			@unlink($tmp . '/sub/link.yaml');
			@unlink($tmp . '/real.yaml');
			@rmdir($tmp . '/sub');
			@rmdir($tmp);
		}
	});

it('secret redaction leaves zero secret material', function () {
		$doc = [
			'devices' => [
				[
					'hostname'       => 'core-sw-01',
					'community'      => 's3cr3t-comm',
					'authPassword'   => 'super-auth-pass',
					'privPassphrase' => 'super-priv-pass',
					'vaultRef'       => 'vault:secret/cacti#snmp',
					'fileRef'        => '${file:/run/secrets/snmp_pass}',
					'envWithDefault' => '${SNMP_PORT:-fallbackSecret}',
					'envPlain'       => '${CACTI_ENV}',
				],
			],
		];

		$redacted = PlaceholderParser::redact($doc);
		$encoded  = json_encode($redacted);
		expect($encoded)->toBeString();

		expect($encoded)->not->toContain('s3cr3t-comm');
		expect($encoded)->not->toContain('super-auth-pass');
		expect($encoded)->not->toContain('super-priv-pass');
		expect($encoded)->not->toContain('fallbackSecret');
		expect($encoded)->not->toContain('/run/secrets/snmp_pass');
		expect($redacted['devices'][0]['envPlain'])->toBe('${CACTI_ENV}');
	});

it('enforces expanded depth at alias use including cache hits', function () {
		$parser = new YamlParser(maxDepth: 3);

		// Shallow use (depth 1 + relative depth 1 = 2 <= 3) succeeds.
		$shallow = $parser->parseDocument("a: &a [1]\nok: *a\n");
		expect($shallow['ok'])->toBe([1]);

		// Cache hit at depth 3 (depth 3 + relative depth 1 = 4 > 3) must fail.
		try {
			$parser->parseDocument("a: &a [1]\nok: *a\nb:\n  c:\n    d: *a\n");
			$this->fail('Expected maxDepth rejection on cached alias use.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('nesting depth');
		}

		// First use directly at depth 3 (depth 3 + relative depth 1 = 4 > 3) must fail.
		try {
			$parser->parseDocument("a: &a [1]\nb:\n  c:\n    d: *a\n");
			$this->fail('Expected maxDepth rejection on initial deep alias use.');
		} catch (YamlException $e) {
			expect($e->getMessage())->toContain('nesting depth');
		}
	});

it('xml empty input restores libxml state and script path blocks smuggled metachars', function () {
		$prevLibxml = libxml_use_internal_errors(false);

		try {
			foreach (['', "   \n", "<cacti>\0</cacti>"] as $badXml) {
				try {
					TemplateDecompiler::decompile($badXml);
					$this->fail('Expected TemplateDecompiler to reject invalid XML.');
				} catch (YamlException $e) {
					expect($e->getMessage())->not->toBeEmpty();
				}

				expect(libxml_use_internal_errors())->toBeFalse();

				try {
					DataQueryCompiler::decompile($badXml);
					$this->fail('Expected DataQueryCompiler to reject invalid XML.');
				} catch (YamlException $e) {
					expect($e->getMessage())->not->toBeEmpty();
				}

				expect(libxml_use_internal_errors())->toBeFalse();
			}
		} finally {
			libxml_use_internal_errors($prevLibxml);
		}

		$scriptErrors = DataQueryValidator::validate([
			'apiVersion' => DataQueryValidator::API_VERSION,
			'kind'       => 'ScriptDataQuery',
			'metadata'   => [
				'name'       => 'evil-script',
				'outputFile' => 'resource/script_queries/evil_script.xml',
			],
			'spec' => [
				'scriptPath'      => '|path_cacti|/scripts/query.pl; id',
				'outputDelimiter' => ':',
				'fields'          => [
					'idx' => [
						'name'      => 'Index',
						'direction' => 'input',
						'queryName' => 'index',
					],
				],
			],
		]);
		expect(implode("\n", $scriptErrors))->toContain('disallowed shell metacharacters');
	});
