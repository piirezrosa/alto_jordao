<?php
// Segurança da conta: ativar/gerenciar a verificação em duas etapas (TOTP).
define('AJ_MFA_LIVRE', true);
require_once 'config.php';
require_once 'csrf_helpers.php';
require_once 'ratelimit_helpers.php';
require_once 'mfa_helpers.php';

$nivel = (string)($_SESSION['usuario_nivel'] ?? '');
if (!isset($_SESSION['usuario_id']) || !mfa_nivel_painel($nivel) || !in_array($_SESSION['mfa'] ?? '', ['ok', 'configurar'], true)) {
    header("Location: login.php"); exit();
}
mfa_schema($pdo);
$uid = (int)$_SESSION['usuario_id'];
$forcado = ($_SESSION['mfa'] ?? '') === 'configurar';
$obrigatorio = mfa_obrigatorio($nivel);
$disponivel = mfa_disponivel();

$q = $pdo->prepare("SELECT id, nome, email, senha, totp_ativo FROM usuarios WHERE id = ?");
$q->execute([$uid]);
$u = $q->fetch(PDO::FETCH_ASSOC);
if (!$u) { header("Location: logout.php"); exit(); }
$ativo = (int)$u['totp_ativo'] === 1;

$erro = ''; $okmsg = '';
$codigos_novos = null;
$chave_rl = 'mfa:' . $uid;

/** Confere o código do aplicativo com limite de tentativas. */
$conferir = function (string $cod) use ($pdo, $chave_rl, $uid): bool {
    if (rl_bloqueio_min($pdo, 'mfa', $chave_rl) > 0) return false;
    if (mfa_verificar_usuario($pdo, $uid, $cod)) { rl_sucesso($pdo, 'mfa', $chave_rl); return true; }
    rl_falha($pdo, 'mfa', $chave_rl);
    return false;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $disponivel) {
    csrf_exigir();
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'ativar' && !$ativo) {
        $segredo = (string)($_SESSION['mfa_setup'] ?? '');
        if (rl_bloqueio_min($pdo, 'mfa', $chave_rl) > 0) {
            $erro = 'Muitas tentativas. Aguarde alguns minutos.';
        } elseif ($segredo === '') {
            $erro = 'Sessão de ativação expirou. Recarregue a página.';
        } else {
            $passo = mfa_conferir($segredo, (string)($_POST['codigo'] ?? ''));
            if ($passo === null) {
                rl_falha($pdo, 'mfa', $chave_rl);
                $erro = 'Código incorreto. Confira o horário do celular e tente de novo.';
            } else {
                rl_sucesso($pdo, 'mfa', $chave_rl);
                $codigos_novos = mfa_ativar($pdo, $uid, $segredo, $passo);
                unset($_SESSION['mfa_setup']);
                session_regenerate_id(true);
                $_SESSION['mfa'] = 'ok';
                $ativo = true; $forcado = false;
                mfa_log($pdo, $uid, 'mfa_ativado', $uid, 'Verificação em duas etapas ativada');
            }
        }
    } elseif ($acao === 'novos_codigos' && $ativo) {
        if ($conferir((string)($_POST['codigo'] ?? ''))) {
            $codigos_novos = mfa_gerar_recuperacao($pdo, $uid);
            mfa_log($pdo, $uid, 'mfa_codigos_novos', $uid, 'Códigos de recuperação gerados de novo');
        } else {
            $erro = 'Código incorreto ou muitas tentativas.';
        }
    } elseif ($acao === 'desativar' && $ativo && !$obrigatorio) {
        if (!password_verify((string)($_POST['senha'] ?? ''), (string)$u['senha'])) {
            rl_falha($pdo, 'mfa', $chave_rl);
            $erro = 'Senha incorreta.';
        } elseif ($conferir((string)($_POST['codigo'] ?? ''))) {
            mfa_desativar($pdo, $uid);
            mfa_log($pdo, $uid, 'mfa_desativado', $uid, 'Verificação em duas etapas desativada pelo próprio usuário');
            $ativo = false;
            $okmsg = 'Verificação em duas etapas desativada.';
        } else {
            $erro = 'Código incorreto ou muitas tentativas.';
        }
    }
}

// Segredo novo (só fica na sessão até o usuário confirmar com um código)
$segredo_setup = '';
if ($disponivel && !$ativo) {
    if (empty($_SESSION['mfa_setup'])) $_SESSION['mfa_setup'] = mfa_novo_segredo();
    $segredo_setup = (string)$_SESSION['mfa_setup'];
}
$restam = ($ativo && $disponivel) ? mfa_recuperacao_restantes($pdo, $uid) : 0;
$voltar = in_array($nivel, ['admin', 'superadmin', 'gerente'], true) ? 'admin_dashboard.php' : 'index.php';
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Segurança da conta | Alto Jordão</title>
    <link rel="stylesheet" href="loja.css?v=<?= filemtime(__DIR__ . '/loja.css') ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <style>
        .mfa-card { max-width: 540px; }
        .mfa-qr { display:flex; justify-content:center; background:#fff; border-radius:16px; padding:14px; margin:6px 0 14px; }
        .mfa-qr svg { width: 220px; height: 220px; }
        .mfa-chave { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 15px; letter-spacing: .08em; background:#fff; border-radius:12px; padding:10px 14px; word-break: break-all; text-align:center; margin-bottom:18px; }
        .mfa-codigos { display:grid; grid-template-columns: 1fr 1fr; gap:8px; background:#fff; border-radius:16px; padding:16px; font-family: ui-monospace, Menlo, Consolas, monospace; font-size:15px; margin:12px 0 16px; }
        .mfa-passos { margin: 0 0 18px 18px; font-size:14px; line-height:1.6; }
        .mfa-sep { border:0; border-top:1px solid rgba(0,0,0,.1); margin:26px 0 20px; }
        .mfa-card h2 { font-size:1.15rem; font-weight:800; margin-bottom:10px; }
        .mfa-card .aj-field small { display:block; margin-top:6px; color: var(--aj-soft); font-size:13px; }
    </style>
</head>
<body class="aj-page">

<main class="aj-auth">
    <div class="aj-auth-card mfa-card">
        <h1>Segurança da conta</h1>
        <p>Verificação em duas etapas (TOTP): além da senha, o login pede um código de 6 dígitos gerado no seu celular.</p>

        <?php if (($_GET['aviso'] ?? '') === 'recuperacao' && !$codigos_novos): ?><div class="aj-alert info">Você entrou com um código de recuperação (cada um vale uma vez). Restam <?= (int)$restam ?>. Gere códigos novos abaixo.</div><?php endif; ?>
        <?php if ($erro): ?><div class="aj-alert err" role="alert"><?= htmlspecialchars($erro) ?></div><?php endif; ?>
        <?php if ($okmsg): ?><div class="aj-alert ok"><?= htmlspecialchars($okmsg) ?></div><?php endif; ?>

        <?php if (!$disponivel): ?>
            <div class="aj-alert err">A verificação em duas etapas ainda não está habilitada neste servidor. Quem administra o servidor precisa definir <b>MFA_CHAVE</b> no arquivo <code>.env</code> (gere com <code>php -r "echo bin2hex(random_bytes(32));"</code>).</div>
            <a class="aj-btn aj-btn--ghost aj-btn--block" href="<?= $voltar ?>">Voltar</a>

        <?php elseif ($codigos_novos): ?>
            <div class="aj-alert ok"><?= $ativo ? 'Pronto! A verificação em duas etapas está ativa.' : '' ?> Guarde estes códigos de recuperação em lugar seguro. <b>Eles só aparecem agora</b> e cada um vale uma única vez.</div>
            <div class="mfa-codigos" id="mfaCodigos"><?php foreach ($codigos_novos as $c): ?><span><?= htmlspecialchars($c) ?></span><?php endforeach; ?></div>
            <button type="button" class="aj-btn aj-btn--ghost aj-btn--block" id="mfaCopiar">Copiar códigos</button>
            <a class="aj-btn aj-btn--block" href="<?= $voltar ?>">Já guardei, continuar</a>

        <?php elseif (!$ativo): ?>
            <?php if ($forcado): ?><div class="aj-alert info">Para usar o painel, ative a verificação em duas etapas agora.</div><?php endif; ?>
            <ol class="mfa-passos">
                <li>Instale um aplicativo autenticador (Google Authenticator, Microsoft Authenticator, Authy…).</li>
                <li>Escaneie o QR code abaixo ou digite a chave manualmente.</li>
                <li>Digite o código de 6 dígitos que o aplicativo mostrar.</li>
            </ol>
            <div class="mfa-qr" id="mfaQr" data-uri="<?= htmlspecialchars(mfa_uri((string)$u['email'], $segredo_setup)) ?>" aria-label="QR code"></div>
            <div class="mfa-chave"><?= htmlspecialchars(implode(' ', str_split($segredo_setup, 4))) ?></div>
            <form method="POST" class="aj-form" autocomplete="off"><?= csrf_campo() ?>
                <input type="hidden" name="acao" value="ativar">
                <div class="aj-field">
                    <label for="codigo">Código do aplicativo</label>
                    <input type="text" id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000" required>
                </div>
                <button type="submit" class="aj-btn aj-btn--block">Ativar</button>
            </form>
            <?php if ($forcado): ?><a class="aj-auth-alt" style="display:block;text-align:center;margin-top:16px" href="logout.php">Sair</a><?php endif; ?>

        <?php else: ?>
            <div class="aj-alert ok">Verificação em duas etapas <b>ativa</b>. Códigos de recuperação restantes: <b><?= (int)$restam ?></b>.</div>

            <h2>Gerar novos códigos de recuperação</h2>
            <form method="POST" class="aj-form" autocomplete="off"><?= csrf_campo() ?>
                <input type="hidden" name="acao" value="novos_codigos">
                <div class="aj-field">
                    <label for="c1">Código do aplicativo</label>
                    <input type="text" id="c1" name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000" required>
                    <small>Os códigos antigos deixam de valer.</small>
                </div>
                <button type="submit" class="aj-btn aj-btn--ghost aj-btn--block">Gerar novos códigos</button>
            </form>

            <?php if (!$obrigatorio): ?>
                <hr class="mfa-sep">
                <h2>Desativar</h2>
                <form method="POST" class="aj-form" autocomplete="off"><?= csrf_campo() ?>
                    <input type="hidden" name="acao" value="desativar">
                    <div class="aj-field"><label for="s2">Senha</label><input type="password" id="s2" name="senha" autocomplete="current-password" required></div>
                    <div class="aj-field"><label for="c2">Código do aplicativo</label><input type="text" id="c2" name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="000000" required></div>
                    <button type="submit" class="aj-btn aj-btn--ghost aj-btn--block">Desativar verificação em duas etapas</button>
                </form>
            <?php else: ?>
                <p style="font-size:13px;color:var(--aj-soft);margin-top:18px">Para o seu nível de acesso a verificação é obrigatória e não pode ser desativada.</p>
            <?php endif; ?>
            <a class="aj-auth-alt" style="display:block;text-align:center;margin-top:20px" href="<?= $voltar ?>">Voltar ao painel</a>
        <?php endif; ?>
    </div>
</main>

<script src="js/qrcode.js"></script>
<script>
(function () {
    var el = document.getElementById('mfaQr');
    if (el && window.qrcode) {
        var qr = qrcode(0, 'M');           // o segredo é desenhado aqui no navegador; nada vai para serviço externo
        qr.addData(el.getAttribute('data-uri'));
        qr.make();
        el.innerHTML = qr.createSvgTag(5, 0, 'QR code para o aplicativo autenticador');
    }
    var cp = document.getElementById('mfaCopiar');
    if (cp) cp.addEventListener('click', function () {
        var t = Array.prototype.map.call(document.querySelectorAll('#mfaCodigos span'), function (s) { return s.textContent; }).join('\n');
        if (navigator.clipboard) navigator.clipboard.writeText(t).then(function () { cp.textContent = 'Copiado!'; });
    });
})();
</script>
</body>
</html>
