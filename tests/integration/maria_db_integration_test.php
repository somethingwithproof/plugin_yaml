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

namespace Somethingwithproof\Yaml\Tests\Integration;

use Somethingwithproof\Yaml\Pack\PackService;
use Somethingwithproof\Yaml\Pages;
use Somethingwithproof\Yaml\Query\DataQueryCompiler;
use Somethingwithproof\Yaml\Schema;

/**
 * Live MariaDB 11.8 + Cacti 1.2 integration tests verifying schema installation,
 * 3-tier RBAC realms, hook registration, real Cacti Data Query round-trips,
 * Monitoring Pack persistence, and decoupled ecosystem hooks.
 */

it('web forms validate the submitted cacti token', function () {
		$saved = [$_SERVER, $_POST, $GLOBALS['csrf']];

		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST = [];
			$GLOBALS['csrf'] = array_replace($GLOBALS['csrf'], [
				'auto-session' => false,
				'session'      => false,
				'cookie'       => false,
				'key'          => bin2hex(random_bytes(16)),
				'secret'       => bin2hex(random_bytes(32)),
			]);

			expect(yaml_verify_csrf())->toBeFalse();
			$_POST[$GLOBALS['csrf']['input-name']] = csrf_get_tokens();
			expect(yaml_verify_csrf())->toBeTrue();
		} finally {
			[$_SERVER, $_POST, $GLOBALS['csrf']] = $saved;
		}
	});

it('schema hooks realms pack persistence and stock query round trip', function () {
		$schema = new Schema(false);
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->hooksRegistered())->toBeTrue();

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['yaml']);
		expect($realmCount)->toBe(count(Pages::realms()));

		$service = yaml_service();

		// 1. Live JSON Schema discovery includes plugin_yaml's static schema/yaml.schema.yaml.
		$generated = $service->generateSchema();
		expect($generated['plugins'])->toContain('yaml');
		expect($generated['schema']['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema');

		// 2. Decompile and recompile real Cacti 1.2 stock SNMP and Script Data Queries.
		$cactiRoot = rtrim((string) getenv('CACTI_PATH'), '/');
		$ifXml     = file_get_contents($cactiRoot . '/resource/snmp_queries/interface.xml');
		expect($ifXml)->toBeString();

		$ifYaml     = DataQueryCompiler::decompile($ifXml, 'resource/snmp_queries/interface.xml');
		$ifCompiled = DataQueryCompiler::compileYaml($ifYaml);
		expect($ifCompiled['kind'])->toBe('SnmpDataQuery');
		expect($ifCompiled['xml'])->toContain('<oid_index>.1.3.6.1.2.1.2.2.1.1</oid_index>');

		$diskXml = file_get_contents($cactiRoot . '/resource/script_queries/unix_disk.xml');
		expect($diskXml)->toBeString();

		$diskYaml     = DataQueryCompiler::decompile($diskXml, 'resource/script_queries/unix_disk.xml');
		$diskCompiled = DataQueryCompiler::compileYaml($diskYaml);
		expect($diskCompiled['kind'])->toBe('ScriptDataQuery');
		expect($diskCompiled['xml'])->toContain('<query_name>device</query_name>');

		// 3. Apply a Monitoring Pack against live MariaDB and verify persisted rows.
		$packDir = sys_get_temp_dir() . '/cacti_yaml_int_pack_' . bin2hex(random_bytes(4));
		mkdir($packDir . '/queries', 0750, true);
		file_put_contents($packDir . '/queries/ci_if.yaml', <<<'YAML'
apiVersion: cacti.yaml/v1
kind: SnmpDataQuery
metadata:
  name: ci-int-if
  outputFile: resource/snmp_queries/ci_int_if.xml
spec:
  oidIndex: .1.3.6.1.2.1.2.2.1.1
  indexOrder: [ifIndex]
  indexOrderType: numeric
  fields:
    ifIndex:
      name: Index
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.2.2.1.1
YAML);

		try {
			$packService = $service->packService();
			$exported    = $packService->export($packDir, 'ci-integration-pack', '1.0.0', 'CI Pack');
			$manifest    = $packDir . '/pack.yaml';
			file_put_contents($manifest, $exported['manifestYaml']);

			$plan  = $packService->plan($manifest);
			$apply = $packService->apply($manifest, $plan['planHash'], 'ci', 'cli');
			expect($apply['succeeded'])->toBeTrue();

			$packs   = $service->repository()->listPacks();
			$queries = $service->repository()->listQueries();
			$audits  = $service->repository()->getRecentAudits(10);

			expect($packs)->toHaveCount(1);
			expect($packs[0]['name'])->toBe('ci-integration-pack');
			expect($queries)->toHaveCount(1);
			expect($queries[0]['output_file'])->toBe('resource/snmp_queries/ci_int_if.xml');
			expect($audits)->not->toBeEmpty();

			// 4. Verify Doctor checks and debug info pass against live compiled query XML checksum.
			$checks = yaml_doctor_register_checks(['mode' => 'run', 'plugin' => 'yaml']);
			expect($checks)->toHaveCount(3);

			foreach ($checks as $check) {
				expect((string) ($check['id'] ?? ''))->toStartWith('yaml.');
				expect($check['plugin'] ?? null)->toBe('yaml');
				expect($check['status'] ?? null)->toBe('ok', ($check['id'] ?? '') . ': ' . ($check['message'] ?? ''));
			}

			$debugInfo = yaml_doctor_register_debug_info(['plugin' => 'yaml']);
			expect($debugInfo)->toHaveCount(1);
			expect($debugInfo[0]['id'] ?? null)->toBe('yaml.overview');
			expect($debugInfo[0]['plugin'] ?? null)->toBe('yaml');

			// 5. Verify decoupled CasC and API hooks operate cleanly without plugin_casc/plugin_rest installed.
			$providers = yaml_casc_register_providers([]);
			expect($providers)->toBeArray();
			expect($providers)->toHaveKey('yaml');
			$exportedState = ($providers['yaml']['export'])([]);
			expect($exportedState['packs'])->toHaveCount(1);

			$apiResources = yaml_api_register_resources([]);
			expect($apiResources)->toHaveCount(2);
			expect($apiResources[0]['realm_read'] ?? null)->toBe('yaml_view.php');
			expect($apiResources[0]['handlers'] ?? null)->toBeArray();
		} finally {
			@unlink($cactiRoot . '/resource/snmp_queries/ci_int_if.xml');
			@unlink($packDir . '/queries/ci_if.yaml');
			@unlink($packDir . '/pack.yaml');
			@unlink($packDir . '/cacti-pack.lock.yaml');
			@rmdir($packDir . '/queries');
			@rmdir($packDir);
		}
	});

it('pack rolls back files and database when audit fails', function () {
		$suffix = bin2hex(random_bytes(4));
		$root = sys_get_temp_dir() . '/yaml_rollback_' . $suffix;
		$packDir = $root . '/pack';
		$cactiDir = $root . '/cacti';
		$queryDir = $cactiDir . '/resource/snmp_queries';
		mkdir($packDir . '/queries', 0750, true);
		mkdir($queryDir, 0750, true);

		$name = 'rollback-' . $suffix;
		$outputA = 'resource/snmp_queries/a_' . $suffix . '.xml';
		$outputB = 'resource/snmp_queries/b_' . $suffix . '.xml';
		$repository = yaml_service()->repository();
		$service = new PackService($repository, $cactiDir);
		$trigger = 'yaml_reject_audit_' . $suffix;
		try {
			$stock = file_get_contents(getenv('CACTI_PATH') . '/resource/snmp_queries/interface.xml');
			expect($stock)->toBeString();
			file_put_contents($packDir . '/queries/a.yaml', DataQueryCompiler::decompile($stock, $outputA));
			file_put_contents($packDir . '/queries/b.yaml', DataQueryCompiler::decompile($stock, $outputB));
			$export = $service->export($packDir, $name);
			$manifest = $packDir . '/pack.yaml';
			$lockfile = $packDir . '/' . PackService::LOCKFILE_NAME;
			$oldLock = "# Original formatting\n" . $export['lockYaml'];
			file_put_contents($manifest, $export['manifestYaml']);
			file_put_contents($lockfile, $oldLock);
			file_put_contents($cactiDir . '/' . $outputA, 'Existing query XML');
			$plan = $service->plan($manifest);
			db_execute('SET @yaml_audit_attempted = 0');
			expect($plan['errors'])->toBe([]);

			// A statement retry would succeed despite the transaction's first audit failure.
			expect((bool) db_execute("CREATE TRIGGER $trigger BEFORE INSERT ON plugin_yaml_audit
				FOR EACH ROW BEGIN IF NEW.actor = '$name' AND COALESCE(@yaml_audit_attempted, 0) = 0 THEN
				SET @yaml_audit_attempted = 1;
				SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Test audit unavailable'; END IF; END"))->toBeTrue();
			$apply = $service->apply($manifest, $plan['planHash'], $name);
			expect($apply['succeeded'])->toBeFalse();
			expect(implode(' ', $apply['errors']))->toContain('Cannot record the pack audit');
			expect($apply['writtenFiles'])->toBe([]);
			expect(file_get_contents($cactiDir . '/' . $outputA))->toBe('Existing query XML');
			expect($cactiDir . '/' . $outputB)->not->toBeFile();
			expect(file_get_contents($lockfile))->toBe($oldLock);
			expect($repository->getPackByName($name))->toBeNull();
			expect((int) db_fetch_cell_prepared(
				'SELECT COUNT(*) FROM plugin_yaml_queries WHERE output_file IN (?, ?)', [$outputA, $outputB]
			))->toBe(0);
			expect((int) db_fetch_cell_prepared(
				'SELECT COUNT(*) FROM plugin_yaml_audit WHERE actor = ?', [$name]
			))->toBe(0);
		} finally {
			db_execute("DROP TRIGGER IF EXISTS $trigger");
			foreach ([$cactiDir . '/' . $outputA, $cactiDir . '/' . $outputB, $packDir . '/pack.yaml',
				$packDir . '/' . PackService::LOCKFILE_NAME, $packDir . '/queries/a.yaml', $packDir . '/queries/b.yaml'] as $path) {
				if (is_file($path)) {
					unlink($path);
				}
			}
			foreach ([$packDir . '/queries', $packDir, $queryDir, dirname($queryDir), $cactiDir, $root] as $path) {
				rmdir($path);
			}
		}
	});
