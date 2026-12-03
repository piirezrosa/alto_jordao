<?php
/**
 * ALTO JORDÃO — Content-Security-Policy.
 *
 * CSP_MODO no .env:
 *   report  (padrão) → só observa: o navegador NÃO bloqueia nada, apenas avisa csp_report.php do que seria bloqueado
 *   enforce          → bloqueia de verdade (só depois de semanas sem relatórios inesperados)
 *   off              → não envia o cabeçalho
 *
 * Etapa atual: a política já é rígida em tudo (objetos, <base>, frames, formulários, imagens, fontes, conexões
 * e domínios de script), mas ainda aceita script/estilo inline ('unsafe-inline'), porque o código tem blocos
 * <script> e atributos onclick. As próximas etapas trocam isso por nonce e tiram o 'unsafe-inline' de scripts.
 */

/** Monta a política. $nonce (futuro): quando informado, scripts inline só valem com ele. */
function csp_politica(?string $nonce = null): string
{
    $mp   = "https://*.mercadopago.com https://*.mercadolibre.com https://*.mlstatic.com";
    $ps   = "https://*.pagseguro.com.br https://*.pagseguro.com https://*.pagbank.com.br";
    $card = "https://*.cardinalcommerce.com";   // autenticação 3DS dos cartões

    $script = "'self'" . ($nonce ? " 'nonce-$nonce'" : " 'unsafe-inline'")
            . " https://cdn.jsdelivr.net https://sdk.mercadopago.com $mp $ps";

    $d = [
        "default-src 'self'",
        "script-src $script",
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
        "font-src 'self' data: https://fonts.gstatic.com",
        "img-src 'self' data: blob: $mp $ps",
        "connect-src 'self' https://viacep.com.br $mp $ps",
        "frame-src 'self' $mp $ps $card",
        "form-action 'self' $mp $ps $card https://*.melhorenvio.com.br",
        "object-src 'none'",
        "base-uri 'self'",
        "frame-ancestors 'self'",
        "report-uri csp_report.php",   // só report-uri: com report-to junto o Chrome adia/ignora o envio
    ];
    return implode('; ', $d);
}

/** Envia o cabeçalho conforme CSP_MODO. Chamado por config.php antes de qualquer saída. */
function csp_enviar(): void
{
    if (headers_sent()) return;
    $modo = strtolower(trim((string)env('CSP_MODO', 'report')));
    if (!in_array($modo, ['report', 'enforce'], true)) return;
    header(($modo === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only') . ': ' . csp_politica());
}

function csp_schema(PDO $pdo): void
{
    static $feito = false;
    if ($feito || !schema_auto()) return;
    $feito = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS csp_relatorios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            hash CHAR(40) NOT NULL,
            diretiva VARCHAR(60) NOT NULL,
            bloqueado VARCHAR(255) NOT NULL,
            pagina VARCHAR(255) NOT NULL,
            arquivo VARCHAR(255) NULL,
            linha INT NULL,
            qtd INT NOT NULL DEFAULT 1,
            primeiro DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            ultimo DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_hash (hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        error_log('[CSP SCHEMA] ' . $e->getMessage() . ' — veja docker/db/01-schema.sql');
    }
}

/** Tira consulta e fragmento (podem carregar tokens) e limita o tamanho. Mantém 'inline', 'eval' etc. */
function csp_limpar_uri(string $u, bool $so_caminho = false): string
{
    $u = trim($u);
    if ($u === '' || !preg_match('#^[a-z][a-z0-9+.-]*://#i', $u)) return mb_substr($u, 0, 120);   // inline, eval, data, self…
    $p = parse_url($u);
    if (!$p || empty($p['host'])) return mb_substr(preg_replace('/[?#].*/', '', $u), 0, 120);
    $caminho = $p['path'] ?? '';
    return mb_substr($so_caminho ? ($caminho ?: '/') : ($p['scheme'] . '://' . $p['host'] . $caminho), 0, 250);
}

/** Registra uma violação (agrupada: a mesma ocorrência só soma o contador). */
function csp_registrar(PDO $pdo, array $r): void
{
    $dir  = mb_substr(preg_replace('/[^a-z0-9-]/i', '', (string)($r['effective-directive'] ?? $r['effectiveDirective'] ?? $r['violated-directive'] ?? '')), 0, 60);
    $bloq = csp_limpar_uri((string)($r['blocked-uri'] ?? $r['blockedURL'] ?? ''));
    $pag  = csp_limpar_uri((string)($r['document-uri'] ?? $r['documentURL'] ?? ''), true);
    $arq  = csp_limpar_uri((string)($r['source-file'] ?? $r['sourceFile'] ?? ''), true);
    $lin  = (int)($r['line-number'] ?? $r['lineNumber'] ?? 0);
    if ($dir === '') return;
    $h = sha1("$dir|$bloq|$pag|$arq|$lin");

    $up = $pdo->prepare("UPDATE csp_relatorios SET qtd = qtd + 1, ultimo = NOW() WHERE hash = ?");
    $up->execute([$h]);
    if ($up->rowCount() > 0) return;
    // limite de linhas: não deixa a tabela crescer sem fim
    if ((int)$pdo->query("SELECT COUNT(*) FROM csp_relatorios")->fetchColumn() >= 3000) return;
    try {
        $pdo->prepare("INSERT INTO csp_relatorios (hash, diretiva, bloqueado, pagina, arquivo, linha) VALUES (?,?,?,?,?,?)")
            ->execute([$h, $dir, $bloq, $pag, $arq ?: null, $lin ?: null]);
    } catch (Throwable $e) { /* duas requisições iguais ao mesmo tempo: a outra já gravou */ }
}
