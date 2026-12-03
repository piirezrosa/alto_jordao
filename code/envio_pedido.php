<?php
// Etiqueta de envio de um pedido: comprar, imprimir, rastrear e cancelar (Melhor Envio).
require_once 'config.php';
require_once 'csrf_helpers.php';
require_once 'envio_helpers.php';

$nivel = (string)($_SESSION['usuario_nivel'] ?? '');
if (!in_array($nivel, ['admin', 'superadmin', 'gerente', 'operador'], true)) { header("Location: login.php"); exit(); }
$pode_comprar = in_array($nivel, ['admin', 'superadmin'], true);    // gasta dinheiro da carteira: só admin
$ve_custo     = $nivel === 'superadmin';                            // custo de frete é dado de margem
$uid = (int)($_SESSION['usuario_id'] ?? 0);
envio_schema($pdo);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$q = $pdo->prepare("SELECT p.*, u.nome AS cliente FROM pedidos p JOIN usuarios u ON u.id = p.usuario_id WHERE p.id = ?");
$q->execute([$id]);
$ped = $q->fetch(PDO::FETCH_ASSOC);
if (!$ped) { header("Location: entregas.php"); exit(); }

$erro = ''; $ok = '';
$env = envio_buscar($pdo, $id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_exigir();
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'comprar' && $pode_comprar) {
        $servico = (int)($_POST['servico'] ?? 0);
        if ($servico <= 0 && $env) $servico = (int)$env['servico_id'];
        if ($servico <= 0) {
            $erro = 'Escolha o serviço de envio.';
        } else {
            $r = envio_comprar($pdo, $id, $servico, (string)($_POST['nf_chave'] ?? ''), $uid);
            if ($r['ok']) $ok = 'Etiqueta comprada e gerada.'; else $erro = $r['erro'];
        }
    } elseif ($acao === 'atualizar') {
        $ok = envio_sincronizar_um($pdo, $id) ? 'Rastreio atualizado.' : 'Nada novo do Melhor Envio.';
    } elseif ($acao === 'imprimir' && $env && !empty($env['me_order_id']) && $env['estado'] === 'gerada') {
        $r = MelhorEnvio::imprimir((string)$env['me_order_id'], env_bool('MELHORENVIO_ETIQUETA_PUBLICA', false));
        $url = is_array($r['dados']) ? (string)($r['dados']['url'] ?? '') : '';
        $host = (string)parse_url($url, PHP_URL_HOST);
        if ($r['erro'] === '' && $url !== '' && preg_match('/(^|\.)melhorenvio\.com\.br$/', $host)) { header("Location: $url"); exit(); }
        $erro = $r['erro'] ?: 'O Melhor Envio não devolveu o link da etiqueta.';
    } elseif ($acao === 'cancelar' && $pode_comprar) {
        $r = envio_cancelar($pdo, $id, mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 120), $uid);
        if ($r['ok']) $ok = 'Etiqueta cancelada. O Melhor Envio estorna o valor em até 12 horas.'; else $erro = $r['erro'];
    } else {
        $erro = 'Ação não permitida.';
    }
    $env = envio_buscar($pdo, $id);
    $q->execute([$id]); $ped = $q->fetch(PDO::FETCH_ASSOC);
}

// Ainda sem etiqueta: serviço do pedido ou, se o frete foi por tabela, cotação para escolher
$servico_pedido = envio_servico_do_pedido($ped['frete_servico'] ?? null);
$opcoes = []; $erro_cotacao = '';
$sem_etiqueta = !$env || $env['estado'] === 'cancelada';
if ($sem_etiqueta && $pode_comprar && $servico_pedido === null) {
    $it = $pdo->prepare("SELECT i.quantidade, i.preco_unitario, pr.id AS pid, pr.peso_kg, pr.largura_cm, pr.altura_cm, pr.comprimento_cm FROM itens_pedido i LEFT JOIN produtos pr ON pr.id = i.produto_id WHERE i.pedido_id = ?");
    $it->execute([$id]);
    $brutos = array_map(fn($l) => ['id' => $l['pid'], 'qtd' => $l['quantidade'], 'preco' => $l['preco_unitario'], 'peso_kg' => $l['peso_kg'], 'largura_cm' => $l['largura_cm'], 'altura_cm' => $l['altura_cm'], 'comprimento_cm' => $l['comprimento_cm']], $it->fetchAll(PDO::FETCH_ASSOC));
    $r = MelhorEnvio::cotar((string)loja_cfg($pdo, 'frete_cep_origem', ''), (string)$ped['end_cep'], frete_normalizar_itens($pdo, $brutos));
    if ($r['ok']) $opcoes = $r['servicos']; else $erro_cotacao = $r['erro'];
}

[$rem, $rem_faltam] = envio_remetente($pdo);
$link_rastreio = envio_link_rastreio($env['codigo_rastreio'] ?? $ped['codigo_rastreio'] ?? null);
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$st_rot = ['pending' => 'Aguardando pagamento', 'released' => 'Paga', 'generated' => 'Gerada', 'posted' => 'Postada', 'delivered' => 'Entregue',
           'canceled' => 'Cancelada', 'undelivered' => 'Não entregue', 'paused' => 'Pausada', 'suspended' => 'Suspensa'];

$devolucoes_pend = $pdo->query("SELECT COUNT(*) FROM devolucoes WHERE status='pendente'")->fetchColumn();
$estoque_critico = $pdo->query("SELECT COUNT(*) FROM produtos WHERE estoque<=3 AND ativo=1")->fetchColumn();
$p_pendente_sb   = $pdo->query("SELECT COUNT(*) FROM pedidos WHERE status='pendente'")->fetchColumn();
define('CONTEUDO_AUTORIZADO', true);
$pagina_atual = 'logistica';
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Etiqueta do pedido #<?= str_pad((string)$id, 4, '0', STR_PAD_LEFT) ?> | Alto Jordão Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="admin_style.css?v=<?= time() ?>">
    <style>
        .env-grid { display:grid; grid-template-columns:1fr 1fr; gap:20px; }
        @media (max-width:900px){ .env-grid { grid-template-columns:1fr; } }
        .env-msg { border-radius:14px; padding:12px 16px; font-size:13px; margin-bottom:16px; }
        .env-msg.ok  { background:rgba(46,125,50,.1); color:var(--success); }
        .env-msg.err { background:rgba(255,77,77,.1); color:var(--danger); }
        .env-msg.aviso { background:#fff8e1; color:#8a6100; border:1px solid #ffe082; }
        .env-dl { display:grid; grid-template-columns:130px 1fr; gap:8px 14px; font-size:13px; padding:4px 22px 20px; }
        .env-dl dt { color:var(--muted); font-weight:700; }
        .env-dl dd { margin:0; font-weight:600; word-break:break-word; }
        .env-form { padding:4px 22px 22px; display:flex; flex-direction:column; gap:12px; }
        .env-form label { font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.5px; color:var(--muted); }
        .env-form input[type=text], .env-form select { border:1px solid var(--border); border-radius:50px; padding:10px 16px; font-family:inherit; font-size:13px; }
        .env-acoes { display:flex; gap:10px; flex-wrap:wrap; padding:4px 22px 22px; }
        .env-acoes form { margin:0; }
        .env-cod { font-family:ui-monospace,Menlo,Consolas,monospace; font-size:15px; font-weight:800; }
    </style>
</head>
<body class="admin-page">
<?php include 'sidebar.php'; ?>
<main class="admin-main">
    <div class="admin-topbar">
        <div>
            <h1>Etiqueta · pedido #<?= str_pad((string)$id, 4, '0', STR_PAD_LEFT) ?></h1>
            <p><?= $h($ped['cliente']) ?> · <a href="entregas.php">← Logística</a></p>
        </div>
    </div>

    <?php if ($ok): ?><div class="env-msg ok"><?= $h($ok) ?></div><?php endif; ?>
    <?php if ($erro): ?><div class="env-msg err" role="alert"><?= $h($erro) ?></div><?php endif; ?>
    <?php if (!MelhorEnvio::configurado()): ?><div class="env-msg aviso">Token do Melhor Envio não configurado (<code>MELHORENVIO_TOKEN</code> no .env). Sem ele não dá para comprar etiqueta.</div><?php endif; ?>
    <?php if ($rem_faltam && $pode_comprar): ?><div class="env-msg aviso">Faltam dados do remetente em <a href="admin_configuracoes.php?secao=frete">Configurações → Frete</a>: <?= $h(implode(', ', $rem_faltam)) ?>.</div><?php endif; ?>

    <div class="env-grid">
        <div class="admin-card">
            <div class="card-header"><span class="card-title">Entrega</span></div>
            <dl class="env-dl">
                <dt>Destinatário</dt><dd><?= $h($ped['cliente']) ?></dd>
                <dt>Endereço</dt><dd><?= $h($ped['end_rua'] . ', ' . $ped['end_numero']) ?><br><?= $h($ped['end_bairro'] . ' · ' . $ped['end_cidade'] . '/' . $ped['end_estado']) ?><br>CEP <?= $h($ped['end_cep']) ?></dd>
                <dt>Serviço escolhido</dt><dd><?= $h($ped['transportadora'] ?: '—') ?> <?= $servico_pedido ? '(serviço ' . (int)$servico_pedido . ')' : '(frete por tabela própria)' ?></dd>
                <dt>Pedido</dt><dd><?= $h($ped['status']) ?> · pagamento <?= $h($ped['status_pagamento']) ?></dd>
            </dl>
        </div>

        <div class="admin-card">
            <div class="card-header"><span class="card-title">Etiqueta</span></div>
        <?php if ($sem_etiqueta): ?>
            <?php if (!$pode_comprar): ?>
                <p style="padding:4px 22px 22px;font-size:13px;color:var(--muted)">Ainda sem etiqueta. A compra é feita por um administrador.</p>
            <?php elseif ($ped['status_pagamento'] !== 'aprovado'): ?>
                <p style="padding:4px 22px 22px;font-size:13px;color:var(--muted)">Só dá para comprar a etiqueta depois que o pagamento for aprovado.</p>
            <?php else: ?>
                <form method="POST" class="env-form"><?= csrf_campo() ?>
                    <input type="hidden" name="acao" value="comprar"><input type="hidden" name="id" value="<?= $id ?>">
                    <?php if ($servico_pedido !== null): ?>
                        <input type="hidden" name="servico" value="<?= (int)$servico_pedido ?>">
                        <div style="font-size:13px">Serviço do pedido: <strong><?= $h($ped['transportadora']) ?></strong> — o mesmo que o cliente escolheu no checkout.</div>
                    <?php else: ?>
                        <label for="servico">Serviço (o pedido usou frete por tabela)</label>
                        <?php if ($opcoes): ?>
                            <select id="servico" name="servico" required>
                                <?php foreach ($opcoes as $o): ?><option value="<?= (int)$o['id'] ?>"><?= $h($o['nome']) ?><?= $ve_custo ? ' — R$ ' . number_format($o['preco'], 2, ',', '.') : '' ?> · <?= (int)$o['prazo'] ?> d.</option><?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div class="env-msg err">Não foi possível cotar: <?= $h($erro_cotacao ?: 'sem serviços para este CEP') ?></div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <label for="nf">Chave da NF-e (opcional)</label>
                    <input type="text" id="nf" name="nf_chave" maxlength="54" inputmode="numeric" placeholder="44 dígitos — deixe vazio para declaração de conteúdo (envio não comercial)">
                    <p style="font-size:12px;color:var(--muted);margin:0">Ao confirmar, o valor da etiqueta é <strong>debitado do saldo da sua carteira no Melhor Envio</strong>.</p>
                    <button type="submit" class="btn-admin-primary" <?= ($rem_faltam || (!$opcoes && $servico_pedido === null)) ? 'disabled' : '' ?>>Comprar etiqueta</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <dl class="env-dl">
                <dt>Situação</dt><dd><?= $h($env['estado'] === 'gerada' ? ($st_rot[$env['me_status'] ?? ''] ?? 'Gerada') : ($env['estado'] === 'carrinho' ? 'No carrinho (ainda não paga)' : ($env['estado'] === 'paga' ? 'Paga, falta gerar' : 'Em andamento'))) ?></dd>
                <dt>Rastreio</dt><dd><?php if (!empty($env['codigo_rastreio'])): ?><span class="env-cod"><?= $h($env['codigo_rastreio']) ?></span><?php if ($link_rastreio): ?> · <a href="<?= $h($link_rastreio) ?>" target="_blank" rel="noopener">acompanhar</a><?php endif; ?><?php else: ?>— (aparece quando a transportadora processa a etiqueta)<?php endif; ?></dd>
                <dt>Transportadora</dt><dd><?= $h($env['transportadora'] ?: $ped['transportadora'] ?: '—') ?></dd>
                <?php if ($ve_custo && $env['valor_etiqueta'] !== null): ?><dt>Valor pago</dt><dd>R$ <?= number_format((float)$env['valor_etiqueta'], 2, ',', '.') ?></dd><?php endif; ?>
                <dt>Protocolo</dt><dd><?= $h($env['protocolo'] ?: '—') ?></dd>
                <?php if (!empty($env['ultimo_erro'])): ?><dt>Último erro</dt><dd style="color:var(--danger)"><?= $h($env['ultimo_erro']) ?></dd><?php endif; ?>
            </dl>
            <div class="env-acoes">
                <?php if ($env['estado'] === 'gerada'): ?>
                    <form method="POST"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="acao" value="imprimir"><button class="btn-admin-primary" type="submit">🖨️ Imprimir etiqueta</button></form>
                    <form method="POST"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="acao" value="atualizar"><button class="btn-admin-ghost" type="submit">↻ Atualizar rastreio</button></form>
                <?php elseif ($pode_comprar && in_array($env['estado'], ['carrinho', 'paga', 'iniciando'], true)): ?>
                    <form method="POST"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="acao" value="comprar"><input type="hidden" name="servico" value="<?= (int)$env['servico_id'] ?>"><button class="btn-admin-primary" type="submit"><?= $env['estado'] === 'paga' ? 'Tentar gerar de novo' : 'Concluir compra' ?></button></form>
                <?php endif; ?>
                <?php if ($pode_comprar && in_array($env['estado'], ['gerada'], true) && !in_array($env['me_status'] ?? '', ['posted', 'delivered'], true)): ?>
                    <form method="POST" onsubmit="return confirm('Cancelar esta etiqueta? O valor volta para a carteira em até 12 horas.')"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="acao" value="cancelar"><input type="hidden" name="motivo" value="Cancelado pela loja"><button class="btn-admin-ghost" type="submit">Cancelar etiqueta</button></form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        </div>
    </div>
</main>
</body>
</html>
