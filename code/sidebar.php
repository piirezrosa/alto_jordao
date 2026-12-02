<?php
// Proteção do arquivo
if (!defined('CONTEUDO_AUTORIZADO')) { exit('Acesso negado.'); }

// Se a conexão com o banco ($pdo) existir, buscamos os badges de forma centralizada
$sb_p_pendente      = 0;
$sb_devolucoes_pend = 0;
$sb_estoque_critico = 0;
$sb_alertas         = 0;
$sb_mensagens       = 0;

if (isset($pdo)) {
    require_once __DIR__ . '/alertas_helpers.php';
    try {
        // Buscas rápidas apenas para alimentar os Badges da Sidebar
        $sb_p_pendente      = (int) $pdo->query("SELECT COUNT(*) FROM pedidos WHERE status='pendente'")->fetchColumn();
        $sb_devolucoes_pend = (int) $pdo->query("SELECT COUNT(*) FROM devolucoes WHERE status='pendente'")->fetchColumn();
        $sb_estoque_critico = (int) $pdo->query("SELECT COUNT(*) FROM produtos WHERE estoque<=3 AND ativo=1")->fetchColumn();
        $sb_alertas         = alertas_nao_lidos($pdo);
        require_once __DIR__ . '/contato_helpers.php';
        $sb_mensagens       = contato_novas($pdo);
    } catch (PDOException $e) {
        // Silencia ou trata o erro para não quebrar o layout caso o banco falhe
    }
}

// Garante que a variável da página atual exista para evitar warnings
$pag_ativa = $pagina_atual ?? '';
?>

<div class="adm-mobilebar">
    <button type="button" aria-label="Abrir menu" onclick="admMenu(true)"><svg viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
    <b>Alto Jordão</b>
</div>
<div class="adm-backdrop" id="admBackdrop" onclick="admMenu(false)"></div>

<aside class="admin-sidebar" id="admSidebar">
    <div class="sb-logo">ALTO JORDÃO</div>

    <div class="sb-section">
        <span class="sb-section-title">Visão Geral</span>
        <a href="admin_dashboard.php" class="sb-item <?= $pag_ativa === 'dashboard' ? 'active' : '' ?>">📊 Dashboard</a>
    </div>

    <div class="sb-section">
        <span class="sb-section-title">Vendas</span>
        <a href="admin_pedidos.php" class="sb-item <?= $pag_ativa === 'pedidos' ? 'active' : '' ?>">
            🛒 Pedidos
            <?php if($sb_p_pendente > 0): ?><span class="sb-badge"><?= $sb_p_pendente ?></span><?php endif; ?>
        </a>
        <a href="admin_vendas.php" class="sb-item <?= $pag_ativa === 'financeiro' ? 'active' : '' ?>">💰 Financeiro</a>
        <?php if (in_array($_SESSION['usuario_nivel'] ?? '', ['admin','superadmin'], true)): ?>
        <a href="admin_despesas.php" class="sb-item <?= $pag_ativa === 'despesas' ? 'active' : '' ?>">🧾 Despesas Fixas</a>
        <?php endif; ?>
        <a href="entregas.php" class="sb-item <?= $pag_ativa === 'logistica' ? 'active' : '' ?>">📦 Logística</a>
        <a href="admin_devolucoes.php" class="sb-item <?= $pag_ativa === 'devolucoes' ? 'active' : '' ?>">
            🔄 Devoluções
            <?php if($sb_devolucoes_pend > 0): ?><span class="sb-badge"><?= $sb_devolucoes_pend ?></span><?php endif; ?>
        </a>
    </div>

    <div class="sb-section">
        <span class="sb-section-title">Catálogo</span>
        <a href="admin_produtos.php" class="sb-item <?= $pag_ativa === 'produtos' ? 'active' : '' ?>">👕 Produtos</a>
        <a href="admin_estoque.php" class="sb-item <?= $pag_ativa === 'estoque' ? 'active' : '' ?>">
            📋 Estoque
            <?php if($sb_estoque_critico > 0): ?><span class="sb-badge"><?= $sb_estoque_critico ?></span><?php endif; ?>
        </a>
        <a href="admin_categorias.php" class="sb-item <?= $pag_ativa === 'categorias' ? 'active' : '' ?>">🏷️ Categorias</a>
        <a href="admin_colecoes.php" class="sb-item <?= $pag_ativa === 'colecoes' ? 'active' : '' ?>">✨ Coleções</a>
        <a href="admin_marcas.php" class="sb-item <?= $pag_ativa === 'marcas' ? 'active' : '' ?>">🔖 Marcas</a>
        <a href="cadastrar_produto.php" class="sb-item <?= $pag_ativa === 'novo_produto' ? 'active' : '' ?>">➕ Novo Produto</a>
    </div>

    <div class="sb-section">
        <span class="sb-section-title">Usuários</span>
        <a href="admin_admins.php" class="sb-item <?= $pag_ativa === 'admin_admins' ? 'active' : '' ?>">🛡️ Administradores</a>
    </div>

    <div class="sb-section">
        <span class="sb-section-title">Marketing</span>
        <a href="admin_cupons.php" class="sb-item <?= $pag_ativa === 'cupons' ? 'active' : '' ?>">🎟️ Cupons</a>
        <a href="admin_mensagens.php" class="sb-item <?= $pag_ativa === 'mensagens' ? 'active' : '' ?>">
            ✉️ Mensagens
            <?php if($sb_mensagens > 0): ?><span class="sb-badge"><?= $sb_mensagens ?></span><?php endif; ?>
        </a>
        <a href="admin_avaliacoes.php" class="sb-item <?= $pag_ativa === 'avaliacoes' ? 'active' : '' ?>">⭐ Avaliações</a>
    </div>

    <div class="sb-section">
        <span class="sb-section-title">Sistema</span>
        <a href="admin_relatorios.php" class="sb-item <?= $pag_ativa === 'relatorios' ? 'active' : '' ?>">📈 Relatórios</a>
        <a href="admin_exportar.php" class="sb-item <?= $pag_ativa === 'exportar' ? 'active' : '' ?>">📑 Exportar Relatórios</a>
        <a href="gerar_relatorio_criptografado.php" class="sb-item <?= $pag_ativa === 'relatorio.criptografado' ? 'active' : '' ?>">💾 Relatório Criptografado</a>
        <a href="admin_logs.php" class="sb-item <?= $pag_ativa === 'logs' ? 'active' : '' ?>">🔍 Logs & Auditoria</a>
        <a href="admin_configuracoes.php" class="sb-item <?= $pag_ativa === 'configuracoes' ? 'active' : '' ?>">⚙️ Configurações</a>
        <a href="admin_alertas.php" class="sb-item <?= $pag_ativa === 'alertas' ? 'active' : '' ?>">
            🚨 Alertas
            <span class="sb-badge" id="sbBadgeAlertas" <?= $sb_alertas > 0 ? '' : 'style="display:none"' ?>><?= $sb_alertas ?></span>
        </a>
        <a href="admin_configuracoes_alertas.php"class="sb-item <?= $pag_ativa === 'config.alertas' ? 'active' : '' ?>">🔔 Config. Alertas</a>
    </div>

    <div class="sb-footer">
        <div class="sb-user">
            <div class="sb-avatar"><?= strtoupper(substr($_SESSION['usuario_nome'] ?? 'A', 0, 1)) ?></div>
            <div class="sb-user-info">
                <small><?= strtoupper($_SESSION['usuario_nivel'] ?? 'admin') ?></small>
                <strong><?= explode(' ', $_SESSION['usuario_nome'] ?? 'Admin')[0] ?></strong>
            </div>
        </div>
        <a href="index.php" class="sb-item">🏪 Ver Loja</a>
        <?php if (($_SESSION['usuario_nivel'] ?? '') === 'superadmin'): ?>
        <a href="admin_csp.php" class="sb-item <?= $pag_ativa === 'csp' ? 'active' : '' ?>">🛡️ Política de segurança</a>
        <?php endif; ?>
        <a href="seguranca_conta.php" class="sb-item">🔐 Segurança da conta</a>
        <a href="logout.php" class="sb-item" style="color: var(--danger, #ff4d4d);">🚪 Sair</a>
    </div>
</aside>

<script>
// Menu lateral no celular + tabelas com rolagem horizontal própria
function admMenu(abrir) {
    document.getElementById('admSidebar').classList.toggle('open', abrir);
    document.getElementById('admBackdrop').classList.toggle('show', abrir);
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') admMenu(false); });
document.querySelectorAll('#admSidebar a').forEach(a => a.addEventListener('click', () => admMenu(false)));
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.admin-main table').forEach(t => {
        if (t.parentElement.classList.contains('tbl-scroll')) return;
        const w = document.createElement('div'); w.className = 'tbl-scroll';
        t.parentNode.insertBefore(w, t); w.appendChild(t);
    });
});
</script>

<?php if (in_array($_SESSION['usuario_nivel'] ?? '', ['admin','superadmin'], true)): ?>
<style>
    #ajToast { position:fixed; right:22px; top:22px; z-index:9999; display:flex; flex-direction:column; gap:10px; width:min(360px, calc(100vw - 32px)); pointer-events:none; }
    .aj-toast-item { pointer-events:auto; position:relative; background:#111; color:#fff; border-radius:18px; padding:14px 40px 14px 16px; font-size:13px; line-height:1.45; box-shadow:0 12px 32px rgba(0,0,0,.3); border-left:5px solid #f57c00; cursor:pointer; animation:ajToastIn .35s ease; }
    .aj-toast-item.critico { border-left-color:#d32f2f; }
    .aj-toast-item strong { display:block; font-size:14px; }
    .aj-toast-item small { display:block; opacity:.7; margin-top:3px; }
    .aj-toast-x { position:absolute; top:8px; right:10px; background:none; border:0; color:#fff; opacity:.6; font-size:18px; cursor:pointer; line-height:1; }
    .aj-toast-x:hover { opacity:1; }
    @keyframes ajToastIn { from { opacity:0; transform:translateY(-12px); } to { opacity:1; transform:none; } }
</style>
<div id="ajToast" aria-live="polite"></div>
<script>
// Consulta api_alertas.php a cada 60 s: atualiza o selo da sidebar e mostra o pop-up (se o admin não o desativou em Config. Alertas).
// Pop-up: 1 alerta novo → mostra o motivo; vários → "Você tem N alertas". Ao abrir o painel avisa dos não lidos uma vez por sessão.
(function () {
    const CHAVE = 'ajAlertaAvisado';
    function lerVisto() { try { const v = sessionStorage.getItem(CHAVE); return v === null ? null : parseInt(v, 10) || 0; } catch (e) { return null; } }
    function gravarVisto(n) { try { sessionStorage.setItem(CHAVE, String(n)); } catch (e) {} }
    let visto = lerVisto();   // null = primeira vez nesta sessão do navegador → avisa de todos os não lidos

    function toast(titulo, sub, critico) {
        const box = document.getElementById('ajToast');
        const t = document.createElement('div');
        t.className = 'aj-toast-item' + (critico ? ' critico' : '');
        const tt = document.createElement('strong'); tt.textContent = titulo;
        t.appendChild(tt);
        if (sub) { const s = document.createElement('small'); s.textContent = sub; t.appendChild(s); }
        const x = document.createElement('button'); x.type = 'button'; x.className = 'aj-toast-x'; x.setAttribute('aria-label', 'Fechar'); x.textContent = '×';
        x.onclick = (ev) => { ev.stopPropagation(); t.remove(); };
        t.appendChild(x);
        t.onclick = () => { window.location = 'admin_alertas.php'; };
        box.appendChild(t);
        setTimeout(() => t.remove(), 15000);
    }

    async function checar() {
        try {
            const r = await fetch('api_alertas.php?desde=' + (visto ?? 0), { cache: 'no-store' });
            const d = await r.json();
            const b = document.getElementById('sbBadgeAlertas');
            if (b) { b.textContent = d.nao_lidos; b.style.display = d.nao_lidos > 0 ? '' : 'none'; }
            if (d.popup && d.novos > 0) {
                if (d.novos === 1 && d.novo) {
                    toast((d.novo.icone || '🔔') + ' ' + d.novo.titulo, (d.novo.descricao || '') || 'Clique para ver', d.novo.nivel === 'critico');
                } else {
                    const total = Math.max(d.novos, d.nao_lidos || 0);
                    toast('🔔 Você tem ' + total + ' alertas', 'Clique para ver todos', (d.alertas || []).some(a => a.nivel === 'critico'));
                }
            }
            if (d.max_id > (visto ?? 0)) { visto = d.max_id; gravarVisto(visto); }
            else if (visto === null) { visto = 0; gravarVisto(0); }
        } catch (e) { /* sem conexão: tenta de novo no próximo ciclo */ }
    }
    checar();
    setInterval(checar, 60000);
})();
</script>
<?php endif; ?>
