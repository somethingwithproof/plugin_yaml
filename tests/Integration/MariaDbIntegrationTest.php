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

use PHPUnit\Framework\TestCase;
use Somethingwithproof\Yaml\Pack\PackService;
use Somethingwithproof\Yaml\Pages;
use Somethingwithproof\Yaml\Query\DataQueryCompiler;
use Somethingwithproof\Yaml\Schema;

/**
 * Live MariaDB 11.8 + Cacti 1.2 integration tests verifying schema installation,
 * 3-tier RBAC realms, hook registration, real Cacti Data Query round-trips,
 * Monitoring Pack persistence, and decoupled ecosystem hooks.
 */
final class MariaDbIntegrationTest extends TestCase {
	/** Verify the POST check using a token issued by the installed Cacti version. */
	public function testWebFormsValidateTheSubmittedCactiToken(): void {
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

			$this->assertFalse(yaml_verify_csrf());
			$_POST[$GLOBALS['csrf']['input-name']] = csrf_get_tokens();
			$this->assertTrue(yaml_verify_csrf());
		} finally {
			[$_SERVER, $_POST, $GLOBALS['csrf']] = $saved;
		}
	}

	/**
	 * Verify schema, hooks, realms, Data Query round-trips, and pack persistence
	 * against a live Cacti 1.2 MariaDB instance.
	 *
	 * @return void
	 */
	public function testSchemaHooksRealmsPackPersistenceAndStockQueryRoundTrip(): void {
		$schema = new Schema(false);
		$this->assertTrue($schema->isCurrent());
		$this->assertTrue($schema->hooksRegistered());

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['yaml']);
		$this->assertSame(count(Pages::realms()), $realmCount);

		$service = yaml_service();

		// 1. Live JSON Schema discovery includes plugin_yaml's static schema/yaml.schema.yaml.
		$generated = $service->generateSchema();
		$this->assertContains('yaml', $generated['plugins']);
		$this->assertSame('https://json-schema.org/draft/2020-12/schema', $generated['schema']['$schema']);

		// 2. Decompile and recompile real Cacti 1.2 stock SNMP and Script Data Queries.
		$cactiRoot = rtrim((string) getenv('CACTI_PATH'), '/');
		$ifXml     = file_get_contents($cactiRoot . '/resource/snmp_queries/interface.xml');
		$this->assertIsString($ifXml);

		$ifYaml     = DataQueryCompiler::decompile($ifXml, 'resource/snmp_queries/interface.xml');
		$ifCompiled = DataQueryCompiler::compileYaml($ifYaml);
		$this->assertSame('SnmpDataQuery', $ifCompiled['kind']);
		$this->assertStringContainsString('<oid_index>.1.3.6.1.2.1.2.2.1.1</oid_index>', $ifCompiled['xml']);

		$diskXml = file_get_contents($cactiRoot . '/resource/script_queries/unix_disk.xml');
		$this->assertIsString($diskXml);

		$diskYaml     = DataQueryCompiler::decompile($diskXml, 'resource/script_queries/unix_disk.xml');
		$diskCompiled = DataQueryCompiler::compileYaml($diskYaml);
		$this->assertSame('ScriptDataQuery', $diskCompiled['kind']);
		$this->assertStringContainsString('<query_name>device</query_name>', $diskCompiled['xml']);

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
			$this->assertTrue($apply['succeeded'], implode('; ', $apply['errors']));

			$packs   = $service->repository()->listPacks();
			$queries = $service->repository()->listQueries();
			$audits  = $service->repository()->getRecentAudits(10);

			$this->assertCount(1, $packs);
			$this->assertSame('ci-integration-pack', $packs[0]['name']);
			$this->assertCount(1, $queries);
			$this->assertSame('resource/snmp_queries/ci_int_if.xml', $queries[0]['output_file']);
			$this->assertNotEmpty($audits);

			// 4. Verify Doctor checks and debug info pass against live compiled query XML checksum.
			$checks = yaml_doctor_register_checks(['mode' => 'run', 'plugin' => 'yaml']);
			$this->assertCount(3, $checks);

			foreach ($checks as $check) {
				$this->assertStringStartsWith('yaml.', (string) ($check['id'] ?? ''));
				$this->assertSame('yaml', $check['plugin'] ?? null);
				$this->assertSame('ok', $check['status'] ?? null, ($check['id'] ?? '') . ': ' . ($check['message'] ?? ''));
			}

			$debugInfo = yaml_doctor_register_debug_info(['plugin' => 'yaml']);
			$this->assertCount(1, $debugInfo);
			$this->assertSame('yaml.overview', $debugInfo[0]['id'] ?? null);
			$this->assertSame('yaml', $debugInfo[0]['plugin'] ?? null);

			// 5. Verify decoupled CasC and API hooks operate cleanly without plugin_casc/plugin_rest installed.
			$providers = yaml_casc_register_providers([]);
			$this->assertIsArray($providers);
			$this->assertArrayHasKey('yaml', $providers);
			$exportedState = ($providers['yaml']['export'])([]);
			$this->assertCount(1, $exportedState['packs']);

			$apiResources = yaml_api_register_resources([]);
			$this->assertCount(2, $apiResources);
			$this->assertSame('yaml_view.php', $apiResources[0]['realm_read'] ?? null);
			$this->assertIsArray($apiResources[0]['handlers'] ?? null);
		} finally {
			@unlink($cactiRoot . '/resource/snmp_queries/ci_int_if.xml');
			@unlink($packDir . '/queries/ci_if.yaml');
			@unlink($packDir . '/pack.yaml');
			@unlink($packDir . '/cacti-pack.lock.yaml');
			@rmdir($packDir . '/queries');
			@rmdir($packDir);
		}
	}
	/**
	 * A rejected success audit must roll back installed files and all database rows.
	 */
	public function testPackRollsBackFilesAndDatabaseWhenAuditFails(): void {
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
			$this->assertIsString($stock);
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
			$this->assertSame([], $plan['errors']);

			// A statement retry would succeed despite the transaction's first audit failure.
			$this->assertTrue((bool) db_execute("CREATE TRIGGER $trigger BEFORE INSERT ON plugin_yaml_audit
				FOR EACH ROW BEGIN IF NEW.actor = '$name' AND COALESCE(@yaml_audit_attempted, 0) = 0 THEN
				SET @yaml_audit_attempted = 1;
				SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Test audit unavailable'; END IF; END"));
			$apply = $service->apply($manifest, $plan['planHash'], $name);
			$this->assertFalse($apply['succeeded']);
			$this->assertStringContainsString('Cannot record the pack audit', implode(' ', $apply['errors']));
			$this->assertSame([], $apply['writtenFiles']);
			$this->assertSame('Existing query XML', file_get_contents($cactiDir . '/' . $outputA));
			$this->assertFileDoesNotExist($cactiDir . '/' . $outputB);
			$this->assertSame($oldLock, file_get_contents($lockfile));
			$this->assertNull($repository->getPackByName($name));
			$this->assertSame(0, (int) db_fetch_cell_prepared(
				'SELECT COUNT(*) FROM plugin_yaml_queries WHERE output_file IN (?, ?)', [$outputA, $outputB]
			));
			$this->assertSame(0, (int) db_fetch_cell_prepared(
				'SELECT COUNT(*) FROM plugin_yaml_audit WHERE actor = ?', [$name]
			));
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
	}

}
