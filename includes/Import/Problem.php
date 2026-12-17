<?php
/**
 * Importador do 2.x › um registro que não deu para importar. A mensagem é o
 * motivo que aparece no resultado (em português, para o lojista).
 *
 * @package DropeDelivery
 */

namespace DropeDelivery\Import;

defined( 'ABSPATH' ) || exit;

final class Problem extends \RuntimeException {
}
