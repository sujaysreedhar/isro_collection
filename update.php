<?php
/**
 * update.php
 *
 * php update.php --verify checks the schema without applying migrations.
 * php update.php applies update.sql and verifies the result.
 * The browser view opens in verification mode for signed-in administrators.
 */

declare(strict_types=1);

require_once __DIR__ . '/scripts/update.php';
