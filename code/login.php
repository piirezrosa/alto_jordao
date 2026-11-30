<?php
require_once 'config.php';

// Inicia a sessão para poder salvar os dados do usuário
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Se já estiver logado, manda para a index
if (isset($_SESSION['usuario_id'])) {
    header("Location: index.php");
    exit();
}

$erro = "";
$voltar = ((($_GET['msg'] ?? '') === 'faca_login_para_finalizar') || (($_POST['voltar'] ?? '') === 'checkout.php')) ? 'checkout.php' : '';

require_once 'csrf_helpers.php';
require_once 'ratelimit_helpers.php';
require_once 'mfa_helpers.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    mfa_schema($pdo);
    csrf_exigir();
    $email = trim((string)($_POST['email'] ?? ''));
    $senha = (string)($_POST['senha'] ?? '');

    // Muitas tentativas erradas: bloqueia antes de sequer olhar a senha
    $espera = rl_bloqueio_min($pdo, 'login', $email);
    if ($espera > 0) {
        $erro = "Muitas tentativas. Aguarde cerca de {$espera} min e tente de novo.";
        $email = ''; $senha = '';
    }

    // Busca o usuário pelo e-mail
    $usuario = false;
    if ($erro === '' && $email !== '') {
        $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE email = ?");
        $stmt->execute([$email]);
        $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
        // E-mail inexistente também gasta o mesmo tempo (não revela quais e-mails têm conta)
        if (!$usuario) password_verify($senha, '$2y$10$usesomesillystringforsalt.0123456789abcdefghijklmno');
    }

    // Senhas novas são bcrypt (cadastro.php). Contas antigas em texto puro ainda entram
    // e são convertidas para hash no primeiro login.
    $ok = false;
    if ($usuario) {
        $guardada = (string)$usuario['senha'];
        if (password_verify($senha, $guardada)) {
            $ok = true;
            if (password_needs_rehash($guardada, PASSWORD_DEFAULT)) {
                try { $pdo->prepare("UPDATE usuarios SET senha = ? WHERE id = ?")->execute([password_hash($senha, PASSWORD_DEFAULT), $usuario['id']]); } catch (Throwable $e) { error_log('[LOGIN] não foi possível atualizar o hash: ' . $e->getMessage()); }
            }
        } elseif (strpos($guardada, '$2') !== 0 && hash_equals($guardada, $senha)) {
            $ok = true;
            try { $pdo->prepare("UPDATE usuarios SET senha = ? WHERE id = ?")->execute([password_hash($senha, PASSWORD_DEFAULT), $usuario['id']]); } catch (Throwable $e) { error_log('[LOGIN] não foi possível atualizar o hash: ' . $e->getMessage()); }
        }
    }
    if ($ok) {
        rl_sucesso($pdo, 'login', $email);
        $nivel = (string)$usuario['nivel'];
        $voltar_ok = (($_POST['voltar'] ?? '') === 'checkout.php') ? 'checkout.php' : '';
        $mfa_on = mfa_disponivel() && mfa_nivel_painel($nivel);

        if ($mfa_on && (int)($usuario['totp_ativo'] ?? 0) === 1) {
            // Senha certa, mas falta o código do aplicativo: ainda NÃO é um login
            session_regenerate_id(true);
            $_SESSION['mfa_pendente'] = ['id' => (int)$usuario['id'], 'ts' => time(), 'voltar' => $voltar_ok];
            header("Location: login_2fa.php");
            exit();
        }

        // 2FA obrigatório e ainda não ativado: entra, mas só consegue abrir a tela de ativação
        $pendente_cfg = $mfa_on && mfa_obrigatorio($nivel);
        aj_sessao_iniciar($usuario, $pendente_cfg ? 'configurar' : 'ok');

        if ($pendente_cfg) {
            header("Location: seguranca_conta.php");
        } elseif ($nivel === 'superadmin' || $nivel === 'admin') {
            header("Location: admin_dashboard.php");
        } else {
            // Quem veio do checkout volta para ele (só destino permitido)
            header("Location: " . ($voltar_ok !== '' ? $voltar_ok : 'index.php'));
        }
        exit();
    } elseif ($erro === '') {
        rl_falha($pdo, 'login', $email);
        $erro = "E-mail ou senha incorretos.";
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Entrar | Alto Jordão</title>
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
</head>
<body class="aj-page">

<?php include 'header.php'; ?>

<main class="aj-auth">
    <div class="aj-auth-card">
        <h1>Entrar</h1>
        <p>Acesse sua conta para ver pedidos e finalizar compras.</p>

        <?php if ($erro): ?><div class="aj-alert err" role="alert"><?= htmlspecialchars($erro) ?></div><?php endif; ?>
        <?php if ($voltar === 'checkout.php' && !$erro): ?><div class="aj-alert info">Entre na sua conta para finalizar a compra. Sua sacola continua guardada.</div><?php endif; ?>

        <form method="POST" class="aj-form"><?= csrf_campo() ?>
            <input type="hidden" name="voltar" value="<?= htmlspecialchars($voltar) ?>">
            <div class="aj-field">
                <label for="email">E-mail</label>
                <input type="email" id="email" name="email" placeholder="seu@email.com" autocomplete="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
            </div>
            <div class="aj-field">
                <label for="senha">Senha</label>
                <input type="password" id="senha" name="senha" autocomplete="current-password" required>
                <button type="button" class="aj-pass-toggle" onclick="ajSenha(this)" aria-label="Mostrar senha" title="Mostrar senha"><svg class="aj-eye-on" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="aj-eye-off" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button>
            </div>
            <button type="submit" class="aj-btn aj-btn--block">Entrar</button>
        </form>

        <p class="aj-auth-alt">Primeira vez aqui? <a href="cadastro.php">Criar conta</a></p>
    </div>
</main>

<script>
function ajSenha(b) {
    const i = document.getElementById('senha'), v = i.type === 'password';
    i.type = v ? 'text' : 'password';
    b.classList.toggle('is-on', v);
    b.setAttribute('aria-label', v ? 'Ocultar senha' : 'Mostrar senha'); b.title = b.getAttribute('aria-label');
}
</script>
<script src="script.js?v=<?= time() ?>"></script>
</body>
</html>
