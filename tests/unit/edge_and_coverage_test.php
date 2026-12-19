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

use Somethingwithproof\Yaml\Cli\CliRunner;
use Somethingwithproof\Yaml\Codec\YamlException;
use Somethingwithproof\Yaml\Codec\YamlParser;
use Somethingwithproof\Yaml\Integration\ApiResources;
use Somethingwithproof\Yaml\Integration\CascProvider;
use Somethingwithproof\Yaml\Integration\DoctorChecks;
use Somethingwithproof\Yaml\Integration\McpAbilities;
use Somethingwithproof\Yaml\Merge\MergePolicy;
use Somethingwithproof\Yaml\Repository\YamlStateRepository;
use Somethingwithproof\Yaml\Schema;
use Somethingwithproof\Yaml\Schema\StaticSchemaLoader;
use Somethingwithproof\Yaml\Service\YamlService;
use Somethingwithproof\Yaml\Settings;
use Somethingwithproof\Yaml\Ui\PagesRenderer;

/**
 * Edge-case unit tests covering Schema migrations, YamlStateRepository CRUD,
 * CLI pack/error paths, Doctor warning/critical paths, StaticSchemaLoader plugin
 * scanning, and Console UI populated views.
 */

function wm_test_edge_and_coverage_test_removeTree(string $dir) {
		if (!is_dir($dir)) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($items as $item) {
			if ($item instanceof \SplFileInfo) {
				if ($item->isDir()) {
					@rmdir($item->getPathname());
				} else {
					@unlink($item->getPathname());
				}
			}
		}

		@rmdir($dir);
	}

afterEach(function () {
		$GLOBALS['__yaml_db_mock'] = null;
	});

it('schema migration and lifecycle branches', function () {
		$db = new class {
			/** @var array<string, string> */
			public array $settings = [];
			/** @var array<string, bool> */
			public array $tables = [];
			public bool $failTableCreate = false;
			public string $pluginVersion = '0.1.0';
			public int $pluginStatus = 1;
			public int $hookCount = 11;
			public int $realmCount = 3;
			/** @var list<string> */
			public array $executed = [];

			/**
			 * Record simulated table creation.
			 *
			 * @param string $plugin Plugin name.
			 * @param string $table Table name.
			 * @param array<string, mixed> $def Table definition.
			 * @return void
			 */
			public function createTable(string $plugin, string $table, array $def): void {
				if (!$this->failTableCreate) {
					$this->tables[$table] = true;
				}
			}

			/**
			 * Simulate db_fetch_cell_prepared queries.
			 *
			 * @param string $sql Query string.
			 * @param array<int, mixed> $params Bound params.
			 * @return mixed
			 */
			public function fetchCell(string $sql, array $params): mixed {
				if (str_contains($sql, 'FROM settings')) {
					return $this->settings[(string) ($params[0] ?? '')] ?? false;
				}

				if (str_contains($sql, 'information_schema.TABLES')) {
					return isset($this->tables[(string) ($params[0] ?? '')]) ? 1 : 0;
				}

				if (str_contains($sql, 'SELECT version FROM plugin_config')) {
					return $this->pluginVersion;
				}

				if (str_contains($sql, 'SELECT status FROM plugin_config')) {
					return $this->pluginStatus;
				}

				if (str_contains($sql, 'FROM plugin_hooks')) {
					return $this->hookCount;
				}

				if (str_contains($sql, 'FROM plugin_realms')) {
					return $this->realmCount;
				}

				return 0;
			}

			/**
			 * Simulate db_execute_prepared statements.
			 *
			 * @param string $sql Query string.
			 * @param array<int, mixed> $params Bound params.
			 * @return bool
			 */
			public function execute(string $sql, array $params): bool {
				$this->executed[] = $sql;

				if (str_contains($sql, 'REPLACE INTO settings')) {
					$this->settings[(string) ($params[0] ?? '')] = (string) ($params[1] ?? '');
				} elseif (str_contains($sql, 'DELETE FROM settings')) {
					unset($this->settings[(string) ($params[0] ?? '')]);
				}

				return true;
			}
		};

		$GLOBALS['__yaml_db_mock'] = $db;
		$schema                    = new Schema(false);

		expect($schema->storedVersion())->toBe(0);
		expect($schema->isCurrent())->toBeFalse();
		expect($schema->migrate())->toBeTrue();
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->recordedPluginVersion())->toBe('0.1.0');
		expect($schema->pluginEnabled())->toBeTrue();
		expect($schema->hooksRegistered())->toBeTrue();

		$schema->recordPluginVersion('0.2.0', 'Author', 'https://example.org');
		$schema->untrackTables();
		$schema->forgetVersion();
		expect($schema->storedVersion())->toBe(0);

		// Refuses downgrade when stored version > code version.
		$db->settings['yaml_schema_version'] = '99';
		expect($schema->migrate())->toBeFalse();

		// Fails cleanly when table creation fails.
		$db->settings['yaml_schema_version'] = '0';
		$db->tables                          = [];
		$db->failTableCreate                 = true;
		expect($schema->migrate())->toBeFalse();
	});

it('repository crud doctor warnings and populated ui', function () {
		$root      = sys_get_temp_dir() . '/plugin_yaml_edge_' . bin2hex(random_bytes(4));
		$cactiRoot = $root . '/cacti';
		mkdir($cactiRoot . '/resource/snmp_queries', 0750, true);
		mkdir($cactiRoot . '/plugins/demo/schema', 0750, true);
		mkdir($cactiRoot . '/plugins/bad/schema', 0750, true);

		file_put_contents($cactiRoot . '/resource/snmp_queries/drifted.xml', '<interface><name>Changed</name></interface>');
		file_put_contents($cactiRoot . '/plugins/demo/schema/demo.schema.yaml', "plugin: demo\nschemaVersion: '1.0'\ntitle: Demo\nconfig:\n  enabled:\n    type: boolean\n    default: true\nstate:\n  active:\n    type: integer\n");
		file_put_contents($cactiRoot . '/plugins/bad/schema/bad.schema.yaml', "plugin: foreign_slug\n");

		$db = new class {
			/** @var array<string, array<string, mixed>> */
			public array $packs = [];
			/** @var list<array<string, mixed>> */
			public array $queries = [];
			/** @var list<array<string, mixed>> */
			public array $audits = [];
			public int $nextId = 1;

			/**
			 * Simulate db_execute_prepared for packs, queries, and audits.
			 *
			 * @param string $sql Query string.
			 * @param array<int, mixed> $params Bound params.
			 * @return bool
			 */
			public function execute(string $sql, array $params): bool {
				if (str_contains($sql, 'INTO plugin_yaml_packs')) {
					$this->packs[(string) $params[0]] = [
						'id'              => $this->nextId++,
						'name'            => $params[0],
						'version'         => $params[1],
						'manifest_sha256' => $params[2],
						'lock_sha256'     => $params[3],
						'source_path'     => $params[4],
						'applied_at'      => $params[5],
						'applied_by'      => $params[6],
						'status'          => $params[7],
						'metadata_json'   => $params[8],
					];
				} elseif (str_contains($sql, 'INTO plugin_yaml_queries')) {
					$this->queries[] = [
						'id'          => $this->nextId++,
						'name'        => $params[0],
						'kind'        => $params[1],
						'output_file' => $params[2],
						'xml_sha256'  => $params[3],
						'updated_at'  => $params[4],
					];
				} elseif (str_contains($sql, 'INTO plugin_yaml_audit')) {
					$this->audits[] = [
						'id'           => $this->nextId++,
						'occurred_at'  => $params[0],
						'actor'        => $params[1],
						'source'       => $params[2],
						'action'       => $params[3],
						'plan_hash'    => $params[4],
						'status'       => $params[5],
						'summary_json' => $params[6],
					];
				}

				return true;
			}

			/**
			 * Simulate db_fetch_assoc_prepared.
			 *
			 * @param string $sql Query string.
			 * @param array<int, mixed> $params Bound params.
			 * @return list<array<string, mixed>>
			 */
			public function fetchAssoc(string $sql, array $params): array {
				if (str_contains($sql, 'FROM plugin_yaml_packs')) {
					return array_values($this->packs);
				}

				if (str_contains($sql, 'FROM plugin_yaml_queries')) {
					return $this->queries;
				}

				if (str_contains($sql, 'FROM plugin_yaml_audit')) {
					return $this->audits;
				}

				return [];
			}

			/**
			 * Simulate db_fetch_row_prepared.
			 *
			 * @param string $sql Query string.
			 * @param array<int, mixed> $params Bound params.
			 * @return array<string, mixed>
			 */
			public function fetchRow(string $sql, array $params): array {
				return $this->packs[(string) ($params[0] ?? '')] ?? [];
			}

			/**
			 * Simulate db_fetch_insert_id.
			 *
			 * @return int
			 */
			public function insertId(): int {
				return $this->nextId - 1;
			}
		};

		try {
			$GLOBALS['__yaml_db_mock'] = $db;
			$repo                      = new YamlStateRepository(false);

			$repo->upsertPack('net-pack', '2.0.0', str_repeat('a', 64), str_repeat('b', 64), '/packs/net.yaml', 'admin', 'applied', ['name' => 'net-pack']);
			expect($repo->upsertQuery('drifted', 'SnmpDataQuery', 'resource/snmp_queries/drifted.xml', str_repeat('0', 64)))->toBeTrue();
			$auditId = $repo->recordAudit('admin', 'cli', 'reload', str_repeat('c', 64), 'succeeded', ['ok' => true]);

			expect($auditId)->toBeGreaterThan(0);
			expect($repo->listPacks())->toHaveCount(1);
			expect($repo->getPackByName('net-pack'))->not->toBeNull();
			expect($repo->listQueries())->toHaveCount(1);
			expect($repo->getRecentAudits(10))->toHaveCount(1);

			// Verify plugin directory schema discovery loads valid demo plugin and isolates foreign-slug plugin.
			$discovered = StaticSchemaLoader::discover($cactiRoot . '/plugins');
			expect($discovered)->toHaveKey('demo');
			expect($discovered)->not->toHaveKey('bad');

			// Missing source triggers Doctor warning + critical fragment check + query checksum drift warning.
			$settings = new Settings([$root . '/does-not-exist.yaml'], MergePolicy::STRICT, $root, false);
			$service  = new YamlService($settings, $repo, $cactiRoot, dirname(__DIR__, 2));

			$checks = DoctorChecks::build(static fn (): YamlService => $service, static fn (): Settings => $settings, $cactiRoot);
			expect($checks[0]['status'])->toBe('warn');
			expect($checks[1]['status'])->toBe('fail');
			expect($checks[2]['status'])->toBe('warn');

			// Verify populated UI tables render packs and audits.
			$html = PagesRenderer::renderViewPage($service->exportRedactedState(), $service->discoverSchemas(), $repo->listPacks(), $repo->getRecentAudits(10));
			expect($html)->toContain('net-pack');
			expect($html)->toContain('reload');

			// Verify ApiResources populated pack list, get, & codec closures.
			$resources = ApiResources::register([], static fn (): YamlService => $service);
			$packList  = ($resources[0]['handlers']['list'])(['user_id' => 1]);
			expect($packList)->toHaveCount(1);
			expect($packList[0]['id'])->toBe('net-pack');
			$packEntry = ($resources[0]['handlers']['get'])('net-pack', ['user_id' => 1]);
			expect($packEntry)->toBeArray();
			expect($packEntry['version'])->toBe('2.0.0');
			expect(($resources[0]['codec']['decode'])("a: 1\n"))->toBe(['a' => 1]);
			expect(($resources[0]['codec']['encode'])(['a' => 1]))->toBe("a: 1\n");

			// Verify CLI pack-export, pack-validate, pack-plan, pack-apply, and error exit codes.
			$packDir = $root . '/cli_pack';
			mkdir($packDir . '/casc.d', 0750, true);
			file_put_contents($packDir . '/casc.d/00-base.yaml', "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: s1\n");

			$runner = new CliRunner($service);
			expect($runner->run(['decompile'])['exitCode'])->toBe(2);
			expect($runner->run(['compile'])['exitCode'])->toBe(2);
			expect($runner->run(['merge'])['exitCode'])->toBe(2);
			expect($runner->run(['validate'])['exitCode'])->toBe(2);
			expect($runner->run(['reload'])['exitCode'])->toBe(2);
			expect($runner->run(['pack-export'])['exitCode'])->toBe(2);
			expect($runner->run(['pack-validate'])['exitCode'])->toBe(2);
			expect($runner->run(['pack-plan'])['exitCode'])->toBe(2);
			expect($runner->run(['pack-apply'])['exitCode'])->toBe(2);

			$manifestOut = $packDir . '/pack.yaml';
			expect($runner->run(['pack-export', '--dir=' . $packDir, '--name=cli-pack', '--version=1.0.0', '--out=' . $manifestOut])['exitCode'])->toBe(0);
			expect($runner->run(['pack-validate', '--manifest=' . $manifestOut, '--require-lock'])['exitCode'])->toBe(0);

			$planRes = $runner->run(['pack-plan', '--manifest=' . $manifestOut]);
			expect($planRes['exitCode'])->toBe(0);
			preg_match('/planHash=([a-f0-9]{64})/', $planRes['stdout'], $m);
			$apply = $runner->run(['pack-apply', '--manifest=' . $manifestOut, '--confirm=' . $m[1]]);
			expect($apply['exitCode'])->toBe(1);
			expect($apply['stderr'])->toContain('Data Query XML only');

			// Verify duck-typed object registrar in CascProvider without plugin_casc loaded.
			$captured  = null;
			$registrar = new class($captured) {
				/**
				 * Capture registered provider descriptor.
				 *
				 * @param mixed $target Captured reference.
				 */
				public function __construct(public mixed &$target) {
				}

				/**
				 * Store descriptor passed by CascProvider.
				 *
				 * @param mixed $descriptor Provider array or object.
				 * @return void
				 */
				public function register(mixed $descriptor): void {
					$this->target = $descriptor;
				}
			};
			CascProvider::registerProvider($registrar, static fn (): YamlService => $service);
			expect($captured)->toBeArray();
			expect($captured['slug'])->toBe('yaml');

			// Verify MCP userHasViewRealm returns false when userId <= 0.
			expect(McpAbilities::userHasViewRealm(0))->toBeFalse();

			// Verify YamlParser rejects undefined alias, bad block scalar, and bad double-quote escapes.
			foreach (["a: *missing\n", "a: \"bad\\q\"\n", "a: 'unterminated\n", "a: [1, 2\n", "a: {x: 1\n"] as $badYaml) {
				try {
					YamlParser::parse($badYaml);
					$this->fail('Expected YamlException for: ' . $badYaml);
				} catch (YamlException $e) {
					expect($e->getMessage())->not->toBeEmpty();
				}
			}
		} finally {
			wm_test_edge_and_coverage_test_removeTree($root);
		}
	});

it('reload plan hash integrity missing base failure and tracking rollback', function () {
		$root      = sys_get_temp_dir() . '/plugin_yaml_reload_guard_' . bin2hex(random_bytes(4));
		$cactiRoot = $root . '/cacti';
		mkdir($cactiRoot . '/resource/snmp_queries', 0750, true);

		$queryFile  = $root . '/query.yaml';
		$queryYamlA = <<<'YAML'
apiVersion: cacti.yaml/v1
kind: SnmpDataQuery
metadata:
  name: order-test
  outputFile: resource/snmp_queries/order_test.xml
spec:
  oidIndex: .1.3.6.1.2.1.2.2.1.1
  indexOrder: [ifIndex, ifName]
  indexOrderType: numeric
  fields:
    ifIndex:
      name: Index
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.2.2.1.1
    ifName:
      name: Name
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.31.1.1.1.1
YAML;
		$queryYamlB = <<<'YAML'
apiVersion: cacti.yaml/v1
kind: SnmpDataQuery
metadata:
  name: order-test
  outputFile: resource/snmp_queries/order_test.xml
spec:
  oidIndex: .1.3.6.1.2.1.2.2.1.1
  indexOrder: [ifIndex, ifName]
  indexOrderType: numeric
  fields:
    ifName:
      name: Name
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.31.1.1.1.1
    ifIndex:
      name: Index
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.2.2.1.1
YAML;

		$configFile = $root . '/config.yaml';

		try {
			$settings = new Settings([], MergePolicy::STRICT, $root, false);
			$repo     = new YamlStateRepository(false);
			$service  = new YamlService($settings, $repo, $cactiRoot, dirname(__DIR__, 2));

			// 1. Reordering spec.fields in place at the same path must change planHash while unchanged rereads stay identical.
			file_put_contents($queryFile, $queryYamlA);
			$dryA  = $service->reload($queryFile, true);
			$dryA2 = $service->reload($queryFile, true);
			expect($dryA['succeeded'])->toBeTrue();
			expect($dryA2['planHash'])->toBe($dryA['planHash']);

			file_put_contents($queryFile, $queryYamlB);
			$dryB = $service->reload($queryFile, true);
			expect($dryB['succeeded'])->toBeTrue();
			expect($dryB['planHash'])->not->toBe($dryA['planHash']);

			// Restore version A at $queryFile for subsequent reload checks.
			file_put_contents($queryFile, $queryYamlA);

			// 2. Editing LF vs CRLF and int 1 vs float 1.0 at the same path must each change planHash.
			file_put_contents($configFile, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  note: \"a\\nb\"\n  num: 1\n");
			$hashLf  = $service->mergeSources($configFile)['planHash'];
			$hashLf2 = $service->mergeSources($configFile)['planHash'];
			expect($hashLf2)->toBe($hashLf);

			file_put_contents($configFile, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  note: \"a\\r\\nb\"\n  num: 1\n");
			$hashCrlf = $service->mergeSources($configFile)['planHash'];
			expect($hashCrlf)->not->toBe($hashLf);

			file_put_contents($configFile, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  note: \"a\\nb\"\n  num: 1.0\n");
			$hashFloat = $service->mergeSources($configFile)['planHash'];
			expect($hashFloat)->not->toBe($hashLf);

			// 3. Confirmed Data Query reload with empty or missing cactiBasePath must fail.
			$noBaseService = new YamlService($settings, $repo, '', dirname(__DIR__, 2));
			$failedNoBase  = $noBaseService->reload($queryFile, false, $dryA['planHash']);
			expect($failedNoBase['succeeded'])->toBeFalse();
			expect($failedNoBase['message'])->toContain('Cacti base directory');

			// A validated CactiConfig requires the CasC provider to change controller state.
			$genericDry = $noBaseService->reload($configFile, true);
			expect($genericDry['succeeded'])->toBeTrue();
			$genericApply = $noBaseService->reload($configFile, false, $genericDry['planHash']);
			expect($genericApply['succeeded'])->toBeFalse();
			expect($genericApply['message'])->toContain('CasC');

			$controllerHash = str_repeat('a', 64);
			$confirmed = [];
			$delegate = static function (array $doc, string $hash) use (&$controllerHash, &$confirmed): array {
				if ($hash !== '') {
					$confirmed[] = $hash;
				}
				return ['succeeded' => true, 'planHash' => $controllerHash, 'message' => 'ok', 'errors' => []];
			};
			$coupled = new YamlService($settings, $repo, $cactiRoot, dirname(__DIR__, 2), null, $delegate, true);
			$preview = $coupled->reload($configFile, true);
			$controllerHash = str_repeat('b', 64);
			expect($coupled->reload($configFile, false, $preview['planHash'])['succeeded'])->toBeFalse();
			expect($confirmed)->toBe([]);
			$fresh = $coupled->reload($configFile, true);
			expect($coupled->reload($configFile, false, $fresh['planHash'])['succeeded'])->toBeTrue();
			expect($confirmed)->toBe([$controllerHash]);

			// Only a template-declaring fragment determines the local directory for CasC.
			$templateFile = $cactiRoot . '/template.yaml';
			$templateYaml = "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  templates:\n    - path: router.xml\n";
			file_put_contents($templateFile, $templateYaml);
			$bases = [];
			$templateDelegate = static function (array $doc, string $hash, string $actor, string $channel, ?string $baseDir) use (&$bases, $controllerHash): array {
				$bases[] = $baseDir;
				return ['succeeded' => true, 'planHash' => $controllerHash, 'message' => 'ok', 'errors' => []];
			};
			$templates = new YamlService($settings, $repo, $cactiRoot, dirname(__DIR__, 2), null, $templateDelegate, true);
			$sources = [$configFile, $templateFile];
			$templatePreview = $templates->reload($sources, true);
			expect($templatePreview['succeeded'])->toBeTrue();
			expect($templates->reload($sources, false, $templatePreview['planHash'])['succeeded'])->toBeTrue();
			expect($bases)->toBe(array_fill(0, 3, realpath($cactiRoot)));

			$otherFile = $root . '/another-template.yaml';
			file_put_contents($otherFile, str_replace('router.xml', 'other.xml', $templateYaml));
			$ambiguous = $templates->reload([$templateFile, $otherFile], true);
			expect($ambiguous['succeeded'])->toBeFalse();
			expect($ambiguous['message'])->toContain('one manifest directory');
			expect($bases)->toHaveCount(3);

			// 4. Failed upsertQuery must roll back existing XML file contents after XML was actually written.
			$targetXml = $cactiRoot . '/resource/snmp_queries/order_test.xml';
			file_put_contents($targetXml, '<interface><name>Previous</name></interface>');

			$failingDb = new class($targetXml) {
				/** @var list<array<string, mixed>> */
				public array $audits = [];

				/** @var list<?string> */
				public array $writtenXmlSnapshots = [];

				/**
				 * Construct a DB mock capturing XML on disk at the moment tracking runs.
				 *
				 * @param string $targetXml Expected compiled XML destination path.
				 */
				public function __construct(private readonly string $targetXml) {
				}

				/**
				 * Fail plugin_yaml_queries writes while recording written XML snapshots and audit entries.
				 *
				 * @param string $sql Query string.
				 * @param array<int, mixed> $params Bound parameters.
				 * @return bool
				 */
				public function execute(string $sql, array $params): bool {
					if (str_contains($sql, 'INTO plugin_yaml_queries')) {
						$raw                         = is_file($this->targetXml) ? file_get_contents($this->targetXml) : false;
						$this->writtenXmlSnapshots[] = is_string($raw) ? $raw : null;

						return false;
					}

					if (str_contains($sql, 'INTO plugin_yaml_audit')) {
						$this->audits[] = ['status' => $params[5] ?? ''];
					}

					return true;
				}
			};
			$GLOBALS['__yaml_db_mock'] = $failingDb;

			$failedExisting = $service->reload($queryFile, false, $dryA['planHash']);
			expect($failedExisting['succeeded'])->toBeFalse();
			expect($failingDb->writtenXmlSnapshots)->toHaveCount(1);
			expect($failingDb->writtenXmlSnapshots[0])->toBeString();
			expect($failingDb->writtenXmlSnapshots[0])->toContain('<oid_index>.1.3.6.1.2.1.2.2.1.1</oid_index>');
			expect(file_get_contents($targetXml))->toBe('<interface><name>Previous</name></interface>');
			expect($failingDb->audits[0]['status'] ?? '')->toBe('failed');

			// 5. Failed upsertQuery on a brand-new file must remove the newly written XML file.
			unlink($targetXml);
			$failedNew = $service->reload($queryFile, false, $dryA['planHash']);
			expect($failedNew['succeeded'])->toBeFalse();
			expect($failingDb->writtenXmlSnapshots)->toHaveCount(2);
			expect($failingDb->writtenXmlSnapshots[1])->toBeString();
			expect($failingDb->writtenXmlSnapshots[1])->toContain('<oid_index>.1.3.6.1.2.1.2.2.1.1</oid_index>');
			expect($targetXml)->not->toBeFile();
			expect($failingDb->audits[1]['status'] ?? '')->toBe('failed');
		} finally {
			wm_test_edge_and_coverage_test_removeTree($root);
		}
	});
