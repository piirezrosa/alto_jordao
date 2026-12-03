<?php
/**
 * Consulta o Melhor Envio e atualiza status e código de rastreio das etiquetas em andamento
 * (postada → pedido "enviado"; entregue → pedido "entregue"). Só pela linha de comando.
 *
 *   php sincronizar_rastreio.php
 *   docker compose exec web php sincronizar_rastreio.php
 *
 * Agende a cada 30–60 min, por exemplo no cron do servidor:
  *   0,30 * * * * cd /caminho/alto_jordao && docker compose exec -T web php sincronizar_rastreio.php >> /var/log/aj_rastreio.log 2>&1
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/envio_helpers.php';

if (!MelhorEnvio::configurado()) { fwrite(STDERR, "MELHORENVIO_TOKEN não configurado.\n"); exit(1); }
$n = envio_sincronizar_todos($pdo, 100);
echo date('Y-m-d H:i:s') . " — $n etiqueta(s) atualizada(s).\n";
