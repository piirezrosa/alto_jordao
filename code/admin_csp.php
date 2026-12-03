<?php
// Relatórios da Content-Security-Policy: o que o navegador teria bloqueado. Só superadmin.
require_once 'config.php';
require_once 'csrf_helpers.php';
require_once 'csp_helpers.php';

if (($_SESSION['usuario_nivel'] ?? '') !== 'superadmin') { header("Location: login.php"); exit(); }
csp_schema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_exigir();
    if (($_POST['acao'] ?? '') === 'limpar') {
        $pdo->exec("DELETE FROM csp_relatorios");
        header("Location: admin_csp.php?msg=limpo"); exit();
    }
}

$linhas = $pdo->query("SELECT diretiva, bloqueado, pagina, arquivo, linha, qtd, primeiro, ultimo FROM csp_relatorios ORDER BY ultimo DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);

// Resumo por diretiva e tipo: inline = trabalho nosso (etapas 2 e 3); domínio externo = precisa entrar na lista
$resumo = [];
foreach ($linhas as $l) {
    $tipo = in_array($l['bloqueado'], ['inline', 'eval'], true) ? $l['bloqueado'] : 'domínio externo';
    $k = $l['diretiva'] . ' · ' . $tipo;
    $resumo[$k] = ($resumo[$k] ?? 0) + (int)$l['qtd'];
}
arsort($resumo);

$modo = strtolower(trim((string)env('CSP_MODO', 'report')));
$devolucoes_pend = $pdo->query("SELECT COUNT(*) FROM devolucoes WHERE status='pendente'")->fetchColumn();
$estoque_critico = $pdo->query("SELECT COUNT(*) FROM produtos WHERE estoque<=3 AND ativo=1")->fetchColumn();
$p_pendente_sb   = $pdo->query("SELECT COUNT(*) FROM pedidos WHERE status='pendente'")->fetchColumn();
define('CONTEUDO_AUTORIZADO', true);
$pagina_atual = 'csp';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Política de segurança (CSP) | Alto Jordão Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="admin_style.css?v=<?= time() ?>">
</head>
<body class="admin-page">
<?php include 'sidebar.php'; ?>
<main class="admin-main">
    <div class="admin-topbar">
        <div>
            <h1>Política de segurança (CSP)</h1>
            <p>Modo atual: <strong><?= $modo === 'enforce' ? 'bloqueando' : ($modo === 'off' ? 'desligada' : 'observação (não bloqueia nada)') ?></strong> · veja <code>CSP_MODO</code> no .env</p>
        </div>
        <?php if ($linhas): ?>
        <form method="POST" onsubmit="return confirm('Apagar todos os relatórios?')"><?= csrf_campo() ?>
            <input type="hidden" name="acao" value="limpar"><button class="btn-admin-ghost" type="submit">Limpar relatórios</button>
        </form>
        <?php endif; ?>
    </div>

    <?php if (($_GET['msg'] ?? '') === 'limpo'): ?><div style="background:rgba(46,125,50,.1);color:var(--success);border-radius:14px;padding:12px 16px;font-size:13px;margin-bottom:16px">Relatórios apagados.</div><?php endif; ?>

    <div class="admin-card">
        <div class="card-header"><span class="card-title">Resumo</span></div>
        <?php if (!$resumo): ?>
            <p style="padding:18px">Nenhum relatório ainda. Navegue pela loja, pelo checkout e pelo painel; o que a política bloquearia aparece aqui.</p>
        <?php else: foreach ($resumo as $k => $n): ?>
            <div class="top-acao-row" style="display:flex;justify-content:space-between;padding:10px 18px;border-bottom:1px solid var(--border)"><span><?= $h($k) ?></span><strong><?= (int)$n ?></strong></div>
        <?php endforeach; endif; ?>
    </div>

    <?php if ($linhas): ?>
    <div class="admin-card" style="margin-top:20px">
        <div class="card-header"><span class="card-title">Ocorrências (as 300 mais recentes)</span></div>
        <table class="data-table">
            <thead><tr><th>Regra</th><th>Bloqueado</th><th>Página</th><th>Origem</th><th>Vezes</th><th>Última</th></tr></thead>
            <tbody>
            <?php foreach ($linhas as $l): ?>
                <tr>
                    <td><?= $h($l['diretiva']) ?></td>
                    <td><?= $h($l['bloqueado']) ?></td>
                    <td><?= $h($l['pagina']) ?></td>
                    <td><?= $h(($l['arquivo'] ?? '') . ($l['linha'] ? ':' . $l['linha'] : '')) ?></td>
                    <td><?= (int)$l['qtd'] ?></td>
                    <td><?= $h($l['ultimo']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</main>
</body>
</html>
