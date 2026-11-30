<?php
/**
 * ALTO JORDÃO — Verificação em duas etapas (TOTP, RFC 6238).
 *
 * Código de 6 dígitos de Google Authenticator, Authy, Microsoft Authenticator etc.
 * Sem biblioteca externa e sem envio de e-mail.
 *
 *  - O segredo de cada usuário é guardado CIFRADO (AES-256-GCM) com a chave MFA_CHAVE do .env.
 *  - Um código já usado não vale de novo (guarda-se o último "passo" de 30 s aceito).
 *  - Tolerância de ±30 s de diferença de relógio.
 *  - 8 códigos de recuperação de uso único, guardados só como HMAC.
 *
 * Gerar a chave:  php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   →  MFA_CHAVE=... no .env
 */

const MFA_PERIODO   = 30;   // segundos por código
const MFA_DIGITOS   = 6;
const MFA_JANELA    = 1;    // passos aceitos para cada lado (±30 s)
const MFA_RECUP_QTD = 8;
const MFA_PENDENTE_SEG = 600;   // tempo para digitar o código depois da senha

/** Níveis que usam o painel. Cliente nunca passa pela segunda etapa. */
function mfa_nivel_painel(string $nivel): bool
{
    return in_array($nivel, ['operador', 'gerente', 'admin', 'superadmin'], true);
}

/** Níveis em que o 2FA é obrigatório (MFA_OBRIGATORIO no .env; vazio = ninguém). */
function mfa_obrigatorio(string $nivel): bool
{
    $lista = array_filter(array_map('trim', explode(',', strtolower((string)env('MFA_OBRIGATORIO', 'admin,superadmin')))));
    return in_array($nivel, $lista, true);
}

/** Chave de cifra (32 bytes) derivada de MFA_CHAVE; null se não configurada. */
function mfa_chave(): ?string
{
    $c = (string)env('MFA_CHAVE', '');
    if (strlen($c) < 16) return null;
    return hash('sha256', 'aj-mfa|' . $c, true);
}

function mfa_disponivel(): bool { return mfa_chave() !== null; }

function mfa_schema(PDO $pdo): void
{
    static $feito = false;
    if ($feito || !schema_auto()) return;
    $feito = true;
    try {
        $cols = [];
        foreach ($pdo->query("SHOW COLUMNS FROM usuarios")->fetchAll(PDO::FETCH_ASSOC) as $c) $cols[$c['Field']] = true;
        if (!isset($cols['totp_segredo']))     $pdo->exec("ALTER TABLE usuarios ADD COLUMN totp_segredo VARCHAR(255) NULL DEFAULT NULL");
        if (!isset($cols['totp_ativo']))       $pdo->exec("ALTER TABLE usuarios ADD COLUMN totp_ativo TINYINT(1) NOT NULL DEFAULT 0");
        if (!isset($cols['totp_ultimo_passo'])) $pdo->exec("ALTER TABLE usuarios ADD COLUMN totp_ultimo_passo BIGINT NULL DEFAULT NULL");
        $pdo->exec("CREATE TABLE IF NOT EXISTS usuario_mfa_recuperacao (
            id INT AUTO_INCREMENT PRIMARY KEY,
            usuario_id INT NOT NULL,
            codigo_hash CHAR(64) NOT NULL,
            usado_em DATETIME NULL DEFAULT NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_usuario (usuario_id),
            UNIQUE KEY uq_codigo (usuario_id, codigo_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        error_log('[MFA SCHEMA] ' . $e->getMessage() . ' — veja docker/db/01-schema.sql');
    }
}

// ── Cifra do segredo ─────────────────────────────────────────────────────────
function mfa_cifrar(string $txt): string
{
    $k = mfa_chave();
    if ($k === null) throw new RuntimeException('MFA_CHAVE não configurada');
    $iv = random_bytes(12);
    $ct = openssl_encrypt($txt, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function mfa_decifrar(string $b64): ?string
{
    $k = mfa_chave();
    $bin = base64_decode($b64, true);
    if ($k === null || $bin === false || strlen($bin) < 29) return null;
    $r = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    return $r === false ? null : $r;
}

// ── Base32 (RFC 4648) ────────────────────────────────────────────────────────
function mfa_b32_codificar(string $bin): string
{
    $alf = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $ch) $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $grp) $out .= $alf[bindec(str_pad($grp, 5, '0'))];
    return $out;
}

function mfa_b32_decodificar(string $b32): string
{
    $alf = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[\s=-]+/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $ch) {
        $p = strpos($alf, $ch);
        if ($p === false) return '';
        $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

// ── TOTP ─────────────────────────────────────────────────────────────────────
function mfa_novo_segredo(): string { return mfa_b32_codificar(random_bytes(20)); }   // 160 bits

function mfa_codigo(string $segredo_b32, int $passo): string
{
    $chave = mfa_b32_decodificar($segredo_b32);
    $hash  = hash_hmac('sha1', pack('J', $passo), $chave, true);
    $off   = ord($hash[19]) & 0x0F;
    $n = ((ord($hash[$off]) & 0x7F) << 24) | (ord($hash[$off + 1]) << 16) | (ord($hash[$off + 2]) << 8) | ord($hash[$off + 3]);
    return str_pad((string)($n % (10 ** MFA_DIGITOS)), MFA_DIGITOS, '0', STR_PAD_LEFT);
}

/**
 * Confere o código digitado. Devolve o passo aceito (para guardar) ou null.
 * $ultimo_passo: último passo já usado — códigos de passos <= ele são recusados (sem reuso).
 */
function mfa_conferir(string $segredo_b32, string $digitado, ?int $ultimo_passo = null, ?int $agora = null): ?int
{
    $digitado = preg_replace('/\D/', '', $digitado);
    if (strlen($digitado) !== MFA_DIGITOS) return null;
    $atual = intdiv($agora ?? time(), MFA_PERIODO);
    $achou = null;
    for ($d = -MFA_JANELA; $d <= MFA_JANELA; $d++) {
        $p = $atual + $d;
        // percorre sempre todos os passos (tempo constante)
        if (hash_equals(mfa_codigo($segredo_b32, $p), $digitado) && ($ultimo_passo === null || $p > $ultimo_passo)) $achou = $p;
    }
    return $achou;
}

function mfa_uri(string $email, string $segredo_b32): string
{
    $emissor = 'Alto Jordão';
    return 'otpauth://totp/' . rawurlencode($emissor . ':' . $email)
         . '?secret=' . $segredo_b32 . '&issuer=' . rawurlencode($emissor)
         . '&algorithm=SHA1&digits=' . MFA_DIGITOS . '&period=' . MFA_PERIODO;
}

// ── Estado do usuário ────────────────────────────────────────────────────────
function mfa_ativo(PDO $pdo, int $uid): bool
{
    $q = $pdo->prepare("SELECT totp_ativo FROM usuarios WHERE id = ?");
    $q->execute([$uid]);
    return (int)$q->fetchColumn() === 1;
}

/** Confere o código TOTP de um usuário com 2FA ativo e registra o passo (protege contra reuso e corrida). */
function mfa_verificar_usuario(PDO $pdo, int $uid, string $digitado, ?int $agora = null): bool
{
    $q = $pdo->prepare("SELECT totp_segredo, totp_ultimo_passo FROM usuarios WHERE id = ? AND totp_ativo = 1");
    $q->execute([$uid]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    if (!$u || empty($u['totp_segredo'])) return false;
    $segredo = mfa_decifrar((string)$u['totp_segredo']);
    if ($segredo === null) return false;
    $passo = mfa_conferir($segredo, $digitado, $u['totp_ultimo_passo'] === null ? null : (int)$u['totp_ultimo_passo'], $agora);
    if ($passo === null) return false;
    $up = $pdo->prepare("UPDATE usuarios SET totp_ultimo_passo = ? WHERE id = ? AND (totp_ultimo_passo IS NULL OR totp_ultimo_passo < ?)");
    $up->execute([$passo, $uid, $passo]);
    return $up->rowCount() === 1;   // duas requisições simultâneas com o mesmo código: só uma passa
}

/** Ativa o 2FA com um segredo novo (já confirmado pelo usuário) e devolve os códigos de recuperação em texto. */
function mfa_ativar(PDO $pdo, int $uid, string $segredo_b32, int $passo_usado): array
{
    $pdo->prepare("UPDATE usuarios SET totp_segredo = ?, totp_ativo = 1, totp_ultimo_passo = ? WHERE id = ?")
        ->execute([mfa_cifrar($segredo_b32), $passo_usado, $uid]);
    return mfa_gerar_recuperacao($pdo, $uid);
}

function mfa_desativar(PDO $pdo, int $uid): void
{
    $pdo->prepare("UPDATE usuarios SET totp_segredo = NULL, totp_ativo = 0, totp_ultimo_passo = NULL WHERE id = ?")->execute([$uid]);
    $pdo->prepare("DELETE FROM usuario_mfa_recuperacao WHERE usuario_id = ?")->execute([$uid]);
}

// ── Códigos de recuperação ───────────────────────────────────────────────────
function mfa_hash_recuperacao(string $codigo): string
{
    $limpo = strtolower(preg_replace('/[^0-9a-f]/i', '', $codigo));
    return hash_hmac('sha256', $limpo, (string)mfa_chave());
}

/** Troca todos os códigos por 8 novos (64 bits cada). Devolve no formato xxxx-xxxx-xxxx-xxxx. */
function mfa_gerar_recuperacao(PDO $pdo, int $uid): array
{
    $pdo->prepare("DELETE FROM usuario_mfa_recuperacao WHERE usuario_id = ?")->execute([$uid]);
    $ins = $pdo->prepare("INSERT INTO usuario_mfa_recuperacao (usuario_id, codigo_hash) VALUES (?, ?)");
    $out = [];
    for ($i = 0; $i < MFA_RECUP_QTD; $i++) {
        $hex = bin2hex(random_bytes(8));
        $ins->execute([$uid, mfa_hash_recuperacao($hex)]);
        $out[] = implode('-', str_split($hex, 4));
    }
    return $out;
}

function mfa_usar_recuperacao(PDO $pdo, int $uid, string $codigo): bool
{
    if (strlen(preg_replace('/[^0-9a-f]/i', '', $codigo)) !== 16) return false;
    $q = $pdo->prepare("UPDATE usuario_mfa_recuperacao SET usado_em = NOW() WHERE usuario_id = ? AND codigo_hash = ? AND usado_em IS NULL");
    $q->execute([$uid, mfa_hash_recuperacao($codigo)]);
    return $q->rowCount() === 1;
}

function mfa_recuperacao_restantes(PDO $pdo, int $uid): int
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM usuario_mfa_recuperacao WHERE usuario_id = ? AND usado_em IS NULL");
    $q->execute([$uid]);
    return (int)$q->fetchColumn();
}

// ── Sessão ───────────────────────────────────────────────────────────────────
/**
 * Conclui o login: grava o usuário na sessão. $mfa:
 *   'ok'         → pode usar o painel
 *   'configurar' → 2FA obrigatório e ainda não ativado: config.php só deixa abrir a tela de ativação
 */
function aj_sessao_iniciar(array $u, string $mfa = 'ok'): void
{
    session_regenerate_id(true);
    unset($_SESSION['mfa_pendente']);
    $_SESSION['usuario_id']    = $u['id'];
    $_SESSION['usuario_nome']  = $u['nome'];
    $_SESSION['usuario_nivel'] = $u['nivel'];
    $_SESSION['mfa']           = $mfa;
    $_SESSION['ultimo_acesso'] = time();
}

function mfa_log(PDO $pdo, ?int $uid, string $acao, ?int $alvo, string $detalhes): void
{
    try {
        $pdo->prepare("INSERT INTO logs_sistema (usuario_id, acao, tabela, registro_id, detalhes, ip) VALUES (?,?,?,?,?,?)")
            ->execute([$uid, $acao, 'usuarios', $alvo, $detalhes, $_SERVER['REMOTE_ADDR'] ?? 'cli']);
    } catch (Throwable $e) { error_log('[MFA LOG] ' . $e->getMessage()); }
}
