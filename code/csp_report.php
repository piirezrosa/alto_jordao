<?php
// Recebe os relatórios de violação da CSP (enviados pelo navegador, sem login). Sempre responde 204.
define('AJ_SEM_ATIVIDADE', true);
define('AJ_MFA_LIVRE', true);
require_once 'config.php';
require_once 'csp_helpers.php';
require_once 'ratelimit_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
http_response_code(204);

$corpo = file_get_contents('php://input', false, null, 0, 20000);
if ($corpo === false || $corpo === '') exit;
// qualquer um pode postar aqui: limita por IP (60 relatórios em 10 min)
if (rl_contagem_ip($pdo, 'csp', 10) >= 60) exit;
rl_falha($pdo, 'csp', 'csp');

$j = json_decode($corpo, true);
if (!is_array($j)) exit;
csp_schema($pdo);

$lista = [];
if (isset($j['csp-report']) && is_array($j['csp-report'])) {            // report-uri (application/csp-report)
    $lista[] = $j['csp-report'];
} else {                                                                  // report-to (application/reports+json): lista de relatórios
    foreach ($j as $item) {
        if (is_array($item) && ($item['type'] ?? '') === 'csp-violation' && is_array($item['body'] ?? null)) $lista[] = $item['body'];
    }
}
foreach (array_slice($lista, 0, 5) as $r) {
    try { csp_registrar($pdo, $r); } catch (Throwable $e) { error_log('[CSP] ' . $e->getMessage()); }
}
