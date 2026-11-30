<?php
// Segunda etapa do login: código do aplicativo autenticador (ou código de recuperação).
define('AJ_MFA_LIVRE', true);
require_once 'config.php';
require_once 'csrf_helpers.php';
require_once 'ratelimit_helpers.php';
require_once 'mfa_helpers.php';

if (isset($_SESSION['usuario_id'])) { header("Location: index.php"); exit(); }

$p = $_SESSION['mfa_pendente'] ?? null;
if (!is_array($p) || empty($p['id']) || time() - (int)($p['ts'] ?? 0) > MFA_PENDENTE_SEG) {
    unset($_SESSION['mfa_pendente']);
    header("Location: login.php"); exit();
}
$uid = (int)$p['id'];
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_exigir();
    if (isset($_POST['cancelar'])) { unset($_SESSION['mfa_pendente']); header("Location: login.php"); exit(); }

    $chave_rl = 'mfa:' . $uid;
    $espera = rl_bloqueio_min($pdo, 'mfa', $chave_rl);
    if ($espera > 0) {
        $erro = "Muitas tentativas. Aguarde cerca de {$espera} min e tente de novo.";
    } else {
        $digitado = trim((string)($_POST['codigo'] ?? ''));
        $so_digitos = preg_replace('/\D/', '', $digitado);
        $recuperacao = false;
        if (strlen($so_digitos) === MFA_DIGITOS && !preg_match('/[a-f]/i', $digitado)) {
            $ok = mfa_verificar_usuario($pdo, $uid, $digitado);
        } else {
            $recuperacao = true;
            $ok = mfa_usar_recuperacao($pdo, $uid, $digitado);
        }

        $q = $pdo->prepare("SELECT * FROM usuarios WHERE id = ?");
        $q->execute([$uid]);
        $u = $q->fetch(PDO::FETCH_ASSOC);

        if ($ok && $u && ($u['status'] ?? 'ativo') === 'ativo') {
            rl_sucesso($pdo, 'mfa', $chave_rl);
            $voltar = (string)($p['voltar'] ?? '');
            aj_sessao_iniciar($u, 'ok');
            if ($recuperacao) {
                $resta = mfa_recuperacao_restantes($pdo, $uid);
                mfa_log($pdo, $uid, 'mfa_recuperacao_usada', $uid, "Entrou com código de recuperação. Restam $resta.");
                header("Location: seguranca_conta.php?aviso=recuperacao"); exit();   // convida a gerar códigos novos
            }
            if (in_array($u['nivel'], ['admin', 'superadmin'], true)) header("Location: admin_dashboard.php");
            else header("Location: " . ($voltar === 'checkout.php' ? 'checkout.php' : 'index.php'));
            exit();
        }
        rl_falha($pdo, 'mfa', $chave_rl);
        $erro = 'Código inválido ou expirado.';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Verificação em duas etapas | Alto Jordão</title>
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
</head>
<body class="aj-page">

<?php include 'header.php'; ?>

<main class="aj-auth">
    <div class="aj-auth-card">
        <h1>Verificação em duas etapas</h1>
        <p>Abra o aplicativo autenticador e digite o código de 6 dígitos da sua conta Alto Jordão. Sem o celular, use um código de recuperação.</p>

        <?php if ($erro): ?><div class="aj-alert err" role="alert"><?= htmlspecialchars($erro) ?></div><?php endif; ?>

        <form method="POST" class="aj-form" autocomplete="off"><?= csrf_campo() ?>
            <div class="aj-field">
                <label for="codigo">Código</label>
                <input type="text" id="codigo" name="codigo" inputmode="text" autocomplete="one-time-code" maxlength="24" placeholder="000000" required autofocus>
            </div>
            <button type="submit" class="aj-btn aj-btn--block">Confirmar</button>
        </form>
        <form method="POST" class="aj-form" style="margin-top:10px"><?= csrf_campo() ?>
            <button type="submit" name="cancelar" value="1" class="aj-btn aj-btn--ghost aj-btn--block">Voltar ao login</button>
        </form>
    </div>
</main>

<script src="script.js?v=<?= time() ?>"></script>
</body>
</html>
