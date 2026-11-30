<?php
/**
 * Desliga o 2FA de uma conta (perda do celular e dos códigos de recuperação). SÓ pela linha de comando:
 *   php resetar_2fa.php email@loja.com.br
 *   docker compose exec web php resetar_2fa.php email@loja.com.br
 * Na próxima entrada a pessoa ativa o 2FA de novo.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mfa_helpers.php';

$email = $argv[1] ?? '';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Uso: php resetar_2fa.php email@dominio.com\n"); exit(1); }
mfa_schema($pdo);
$q = $pdo->prepare("SELECT id FROM usuarios WHERE email = ?");
$q->execute([$email]);
$id = (int)$q->fetchColumn();
if (!$id) { fwrite(STDERR, "Usuário não encontrado.\n"); exit(1); }
mfa_desativar($pdo, $id);
mfa_log($pdo, null, 'mfa_zerado', $id, "2FA zerado pelo terminal para $email");
echo "2FA desligado para $email (id $id).\n";
