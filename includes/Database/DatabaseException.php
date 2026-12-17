<?php
/**
 * Erro de banco de dados (desfaz a transação em andamento).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Database;

defined( 'ABSPATH' ) || exit;

class DatabaseException extends \RuntimeException {
}
