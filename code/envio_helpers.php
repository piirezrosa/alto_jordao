<?php
/**
 * ALTO JORDÃO — Etiqueta de envio e rastreio pelo Melhor Envio.
 *
 * Fluxo (cada passo é gravado em pedido_envios, então uma falha no meio pode ser retomada sem pagar duas vezes):
 *   1. carrinho  → POST /me/cart               (guarda o id da etiqueta; vale 7 dias)
 *   2. paga      → POST /me/shipment/checkout  (debita o SALDO da carteira Melhor Envio)
 *   3. gerada    → POST /me/shipment/generate  (etiqueta pronta para imprimir)
 *   4. rastreio  → POST /me/shipment/tracking  (código de rastreio e status; também por sincronizar_rastreio.php)
 *   5. cancelada → POST /me/shipment/cancel    (enquanto não foi postada; estorno em até 12 h)
 *
 * Declaração de conteúdo: sem chave de NF-e, a etiqueta vai SEM "invoice" (envio não comercial).
 * Com a chave de 44 dígitos, vai com options.invoice.key (envio comercial).
 */
require_once __DIR__ . '/melhorenvio.php';
require_once __DIR__ . '/loja_helpers.php';   // loja_cfg()
require_once __DIR__ . '/frete_helpers.php';

const ENVIO_ESTADOS_FINAIS = ['delivered', 'canceled'];   // status do Melhor Envio que não precisam mais de consulta

function envio_schema(PDO $pdo): void
{
    static $feito = false;
    if ($feito || !schema_auto()) return;
    $feito = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pedido_envios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            pedido_id INT NOT NULL,
            estado VARCHAR(12) NOT NULL DEFAULT 'iniciando',
            me_order_id VARCHAR(64) NULL,
            protocolo VARCHAR(40) NULL,
            servico_id INT NULL,
            transportadora VARCHAR(80) NULL,
            me_status VARCHAR(20) NULL,
            codigo_rastreio VARCHAR(60) NULL,
            valor_etiqueta DECIMAL(10,2) NULL,
            nf_chave VARCHAR(44) NULL,
            ultimo_erro VARCHAR(255) NULL,
            criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pedido (pedido_id),
            INDEX idx_estado (estado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        error_log('[ENVIO SCHEMA] ' . $e->getMessage() . ' — veja docker/db/01-schema.sql');
    }
}

function envio_buscar(PDO $pdo, int $pedido_id): ?array
{
    $q = $pdo->prepare("SELECT * FROM pedido_envios WHERE pedido_id = ?");
    $q->execute([$pedido_id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Dados do remetente (Configurações → Frete). Devolve [dados, lista de campos que faltam]. */
function envio_remetente(PDO $pdo): array
{
    $c = fn(string $k) => trim((string)loja_cfg($pdo, 'frete_' . $k, ''));
    $doc = preg_replace('/\D/', '', $c('rem_documento'));
    $r = [
        'name'        => $c('rem_nome'),
        'phone'       => preg_replace('/\D/', '', $c('rem_telefone')),
        'email'       => $c('rem_email'),
        'address'     => $c('rem_rua'),
        'number'      => $c('rem_numero'),
        'complement'  => $c('rem_complemento'),
        'district'    => $c('rem_bairro'),
        'city'        => $c('rem_cidade'),
        'state_abbr'  => strtoupper($c('rem_uf')),
        'country_id'  => 'BR',
        'postal_code' => preg_replace('/\D/', '', $c('cep_origem')),
    ];
    if (strlen($doc) === 14) { $r['company_document'] = $doc; $r['state_register'] = $c('rem_ie') ?: 'ISENTO'; }
    else                     { $r['document'] = $doc; }

    $faltam = [];
    foreach (['name' => 'nome', 'phone' => 'telefone', 'email' => 'e-mail', 'address' => 'rua', 'number' => 'número',
              'district' => 'bairro', 'city' => 'cidade', 'state_abbr' => 'UF', 'postal_code' => 'CEP de origem'] as $k => $rot) {
        if ($r[$k] === '') $faltam[] = $rot;
    }
    if (!in_array(strlen($doc), [11, 14], true)) $faltam[] = 'CPF/CNPJ';
    return [$r, $faltam];
}

/**
 * Volume único do pedido: peso somado, maior comprimento e maior largura, alturas empilhadas.
 * (Correios, J&T e Loggi não aceitam vários volumes na mesma etiqueta.)
 */
function envio_volume(array $norm): array
{
    $peso = 0.0; $comp = 0.0; $larg = 0.0; $alt = 0.0;
    foreach ($norm as $n) {
        $peso += $n['peso_kg'] * $n['qtd'];
        $comp  = max($comp, $n['comprimento_cm']);
        $larg  = max($larg, $n['largura_cm']);
        $alt  += $n['altura_cm'] * $n['qtd'];
    }
    return [
        'height' => round(max(FRETE_DIM_MINIMA['altura_cm'], $alt), 1),
        'width'  => round(max(FRETE_DIM_MINIMA['largura_cm'], $larg), 1),
        'length' => round(max(FRETE_DIM_MINIMA['comprimento_cm'], $comp), 1),
        'weight' => round(max(0.1, $peso), 3),
    ];
}

/**
 * Monta o corpo do POST /me/cart a partir do pedido.
 * @return array{0:?array, 1:string}  [payload, erro]
 */
function envio_montar_payload(PDO $pdo, int $pedido_id, int $servico_id, string $nf_chave = ''): array
{
    $q = $pdo->prepare("SELECT p.*, u.nome AS cli_nome, u.email AS cli_email, u.cpf AS cli_cpf, u.telefone AS cli_tel
                        FROM pedidos p JOIN usuarios u ON u.id = p.usuario_id WHERE p.id = ?");
    $q->execute([$pedido_id]);
    $p = $q->fetch(PDO::FETCH_ASSOC);
    if (!$p) return [null, 'Pedido não encontrado.'];

    [$from, $faltam] = envio_remetente($pdo);
    if ($faltam) return [null, 'Preencha os dados do remetente em Configurações → Frete: ' . implode(', ', $faltam) . '.'];

    $cep = preg_replace('/\D/', '', (string)$p['end_cep']);
    $uf  = strtoupper(trim((string)$p['end_estado']));
    foreach (['end_rua' => 'rua', 'end_numero' => 'número', 'end_bairro' => 'bairro', 'end_cidade' => 'cidade'] as $col => $rot) {
        if (trim((string)$p[$col]) === '') return [null, "Endereço de entrega incompleto no pedido (falta $rot)."];
    }
    if (strlen($cep) !== 8 || strlen($uf) !== 2) return [null, 'Endereço de entrega incompleto no pedido (CEP ou UF).'];

    $to = [
        'name'        => trim((string)$p['cli_nome']),
        'email'       => trim((string)$p['cli_email']),
        'address'     => trim((string)$p['end_rua']),
        'number'      => trim((string)$p['end_numero']),
        'complement'  => '',
        'district'    => trim((string)$p['end_bairro']),
        'city'        => trim((string)$p['end_cidade']),
        'state_abbr'  => $uf,
        'country_id'  => 'BR',
        'postal_code' => $cep,
    ];
    $tel = preg_replace('/\D/', '', (string)$p['cli_tel']);
    if (strlen($tel) >= 10) $to['phone'] = $tel;
    $cpf = preg_replace('/\D/', '', (string)$p['cli_cpf']);
    if (strlen($cpf) === 11) $to['document'] = $cpf;

    $it = $pdo->prepare("SELECT i.quantidade, i.preco_unitario, pr.id AS pid, pr.nome, pr.peso_kg, pr.largura_cm, pr.altura_cm, pr.comprimento_cm
                         FROM itens_pedido i LEFT JOIN produtos pr ON pr.id = i.produto_id WHERE i.pedido_id = ?");
    $it->execute([$pedido_id]);
    $linhas = $it->fetchAll(PDO::FETCH_ASSOC);
    if (!$linhas) return [null, 'Pedido sem itens.'];

    $produtos = []; $brutos = []; $valor = 0.0;
    foreach ($linhas as $l) {
        $qtd = max(1, (int)$l['quantidade']);
        $produtos[] = ['name' => mb_substr((string)($l['nome'] ?: 'Produto'), 0, 120), 'quantity' => (string)$qtd, 'unitary_value' => number_format((float)$l['preco_unitario'], 2, '.', '')];
        $brutos[]   = ['id' => $l['pid'], 'qtd' => $qtd, 'preco' => $l['preco_unitario'], 'peso_kg' => $l['peso_kg'],
                       'largura_cm' => $l['largura_cm'], 'altura_cm' => $l['altura_cm'], 'comprimento_cm' => $l['comprimento_cm']];
        $valor += $qtd * (float)$l['preco_unitario'];
    }
    $volume = envio_volume(frete_normalizar_itens($pdo, $brutos));

    $options = ['insurance_value' => round($valor, 2), 'receipt' => false, 'own_hand' => false, 'platform' => 'Alto Jordão'];
    $nf = preg_replace('/\D/', '', $nf_chave);
    if ($nf !== '') {
        if (strlen($nf) !== 44) return [null, 'A chave da NF-e tem 44 dígitos.'];
        $options['invoice'] = ['key' => $nf];
    }
    return [['service' => $servico_id, 'from' => $from, 'to' => $to, 'products' => $produtos, 'volumes' => [$volume], 'options' => $options], ''];
}

/** 'me2' → 2 ; qualquer outra coisa (tabela própria) → null. */
function envio_servico_do_pedido(?string $frete_servico): ?int
{
    return preg_match('/^me(\d+)$/', (string)$frete_servico, $m) ? (int)$m[1] : null;
}

function envio_gravar(PDO $pdo, int $pedido_id, array $campos): void
{
    $sets = []; $vals = [];
    foreach ($campos as $k => $v) { $sets[] = "$k = ?"; $vals[] = $v; }
    $sets[] = "atualizado_em = NOW()";
    $vals[] = $pedido_id;
    $pdo->prepare("UPDATE pedido_envios SET " . implode(', ', $sets) . " WHERE pedido_id = ?")->execute($vals);
}

function envio_log(PDO $pdo, ?int $uid, string $acao, int $pedido_id, string $det): void
{
    try {
        $pdo->prepare("INSERT INTO logs_sistema (usuario_id, acao, tabela, registro_id, detalhes, ip) VALUES (?,?,?,?,?,?)")
            ->execute([$uid, $acao, 'pedidos', $pedido_id, mb_substr($det, 0, 250), $_SERVER['REMOTE_ADDR'] ?? 'cli']);
    } catch (Throwable $e) { error_log('[ENVIO LOG] ' . $e->getMessage()); }
}

/**
 * Compra a etiqueta (ou retoma uma compra interrompida).
 * Nunca paga duas vezes: o estado de cada passo fica gravado e a linha em pedido_envios é única por pedido.
 * @return array{ok:bool, erro:string}
 */
function envio_comprar(PDO $pdo, int $pedido_id, int $servico_id, string $nf_chave, ?int $uid): array
{
    envio_schema($pdo);
    $falha = fn(string $m) => ['ok' => false, 'erro' => $m];

    $ped = $pdo->prepare("SELECT status, status_pagamento FROM pedidos WHERE id = ?");
    $ped->execute([$pedido_id]);
    $p = $ped->fetch(PDO::FETCH_ASSOC);
    if (!$p) return $falha('Pedido não encontrado.');
    if ($p['status_pagamento'] !== 'aprovado' || in_array($p['status'], ['pendente', 'cancelado'], true)) {
        return $falha('Só dá para comprar etiqueta de pedido com pagamento aprovado.');
    }

    // "Trava": a linha única por pedido impede duas compras ao mesmo tempo (duplo clique, duas abas)
    $env = envio_buscar($pdo, $pedido_id);
    if ($env && $env['estado'] === 'cancelada') {
        $pdo->prepare("DELETE FROM pedido_envios WHERE pedido_id = ? AND estado = 'cancelada'")->execute([$pedido_id]);   // novo ciclo
        $env = null;
    }
    if (!$env) {
        try {
            $pdo->prepare("INSERT INTO pedido_envios (pedido_id, estado, servico_id, nf_chave) VALUES (?, 'iniciando', ?, ?)")
                ->execute([$pedido_id, $servico_id, preg_replace('/\D/', '', $nf_chave) ?: null]);
        } catch (Throwable $e) {
            return $falha('Já existe uma compra em andamento para este pedido. Recarregue a página.');
        }
        $env = envio_buscar($pdo, $pedido_id);
    } elseif ($env['estado'] === 'iniciando') {
        // outra requisição pode estar em curso: só retoma se parada há mais de 2 minutos
        if (time() - strtotime((string)$env['atualizado_em']) < 120) return $falha('Compra em andamento. Aguarde alguns segundos e recarregue.');
        envio_gravar($pdo, $pedido_id, ['estado' => 'iniciando']);
    } elseif ($env['estado'] === 'gerada') {
        return $falha('A etiqueta deste pedido já foi comprada.');
    }
    $servico_id = (int)($env['servico_id'] ?: $servico_id);

    // 1) carrinho
    if (empty($env['me_order_id'])) {
        [$payload, $erro] = envio_montar_payload($pdo, $pedido_id, $servico_id, (string)($env['nf_chave'] ?? $nf_chave));
        if ($payload === null) { $pdo->prepare("DELETE FROM pedido_envios WHERE pedido_id = ? AND estado = 'iniciando' AND me_order_id IS NULL")->execute([$pedido_id]); return $falha($erro); }
        $r = MelhorEnvio::adicionarAoCarrinho($payload);
        $id = is_array($r['dados']) ? (string)($r['dados']['id'] ?? '') : '';
        if ($r['erro'] !== '' || $id === '') {
            $pdo->prepare("DELETE FROM pedido_envios WHERE pedido_id = ? AND estado = 'iniciando' AND me_order_id IS NULL")->execute([$pedido_id]);
            return $falha($r['erro'] ?: 'O Melhor Envio não devolveu o id da etiqueta.');
        }
        envio_gravar($pdo, $pedido_id, ['estado' => 'carrinho', 'me_order_id' => $id, 'protocolo' => is_array($r['dados']) ? mb_substr((string)($r['dados']['protocol'] ?? ''), 0, 40) : null, 'ultimo_erro' => null]);
        $env = envio_buscar($pdo, $pedido_id);
    }
    $me_id = (string)$env['me_order_id'];

    // 2) compra (débito no saldo da carteira)
    if (in_array($env['estado'], ['carrinho', 'iniciando'], true)) {
        if ($env['estado'] === 'carrinho') {   // reserva o passo: só UMA requisição paga
            $claim = $pdo->prepare("UPDATE pedido_envios SET estado = 'iniciando', atualizado_em = NOW() WHERE pedido_id = ? AND estado = 'carrinho'");
            $claim->execute([$pedido_id]);
            if ($claim->rowCount() !== 1) return $falha('Compra em andamento. Aguarde alguns segundos e recarregue.');
        }
        $r = MelhorEnvio::comprar($me_id);
        if ($r['erro'] !== '') {
            envio_gravar($pdo, $pedido_id, ['estado' => 'carrinho', 'ultimo_erro' => mb_substr($r['erro'], 0, 250)]);
            return $falha($r['erro'] . ' (Se for saldo, recarregue a carteira no Melhor Envio e tente de novo — a etiqueta fica guardada no carrinho por 7 dias.)');
        }
        $valor = null; $transp = null;
        foreach ((array)($r['dados']['purchase']['orders'] ?? []) as $o) {
            if (($o['id'] ?? '') === $me_id) { $valor = isset($o['price']) ? (float)$o['price'] : null; $transp = (string)($o['service']['company']['name'] ?? ''); }
        }
        if ($valor === null && isset($r['dados']['purchase']['total'])) $valor = (float)$r['dados']['purchase']['total'];
        envio_gravar($pdo, $pedido_id, ['estado' => 'paga', 'valor_etiqueta' => $valor, 'transportadora' => $transp ?: null, 'ultimo_erro' => null]);
        envio_log($pdo, $uid, 'etiqueta_comprada', $pedido_id, 'Etiqueta Melhor Envio comprada' . ($valor !== null ? ' (R$ ' . number_format($valor, 2, ',', '.') . ')' : ''));
        $env = envio_buscar($pdo, $pedido_id);
    }

    // 3) geração
    if ($env['estado'] === 'paga') {
        $r = MelhorEnvio::gerar($me_id);
        $ok = $r['erro'] === '' && !empty($r['dados'][$me_id]['status']);
        if (!$ok) {
            $m = $r['erro'] ?: (string)($r['dados'][$me_id]['message'] ?? 'Falha ao gerar a etiqueta.');
            envio_gravar($pdo, $pedido_id, ['ultimo_erro' => mb_substr($m, 0, 250)]);
            return $falha("Etiqueta paga, mas não foi gerada: $m. Use \"Tentar gerar de novo\" — não será cobrado outra vez.");
        }
        envio_gravar($pdo, $pedido_id, ['estado' => 'gerada', 'ultimo_erro' => null]);
    }

    // fecha o ciclo no pedido
    $env = envio_buscar($pdo, $pedido_id);
    $pdo->prepare("UPDATE pedidos SET frete_custo = COALESCE(?, frete_custo), transportadora = COALESCE(?, transportadora),
                   status = CASE WHEN status = 'pago' THEN 'em_separacao' ELSE status END WHERE id = ?")
        ->execute([$env['valor_etiqueta'], $env['transportadora'], $pedido_id]);
    envio_sincronizar_um($pdo, $pedido_id);   // já tenta trazer o código de rastreio
    return ['ok' => true, 'erro' => ''];
}

/** Atualiza status e código de rastreio de UMA etiqueta e reflete no pedido. */
function envio_sincronizar_um(PDO $pdo, int $pedido_id): bool
{
    $env = envio_buscar($pdo, $pedido_id);
    if (!$env || empty($env['me_order_id']) || $env['estado'] !== 'gerada') return false;
    return envio_sincronizar_lote($pdo, [$env]) > 0;
}

/** Consulta o status de várias etiquetas de uma vez. Devolve quantas foram atualizadas. */
function envio_sincronizar_lote(PDO $pdo, array $envios): int
{
    if (!$envios) return 0;
    $r = MelhorEnvio::rastrear(array_map(fn($e) => $e['me_order_id'], $envios));
    if ($r['erro'] !== '' || !is_array($r['dados'])) { error_log('[ENVIO] rastreio: ' . $r['erro']); return 0; }

    $n = 0;
    foreach ($envios as $e) {
        $d = $r['dados'][$e['me_order_id']] ?? null;
        if (!is_array($d)) continue;
        $status = mb_substr((string)($d['status'] ?? ''), 0, 20);
        $cod    = trim((string)($d['tracking'] ?? '')) ?: null;
        $pid    = (int)$e['pedido_id'];

        $campos = ['me_status' => $status ?: null];
        if ($cod !== null) $campos['codigo_rastreio'] = mb_substr($cod, 0, 60);
        if ($status === 'canceled') $campos['estado'] = 'cancelada';
        envio_gravar($pdo, $pid, $campos);
        $n++;

        if ($cod !== null) $pdo->prepare("UPDATE pedidos SET codigo_rastreio = ? WHERE id = ?")->execute([mb_substr($cod, 0, 60), $pid]);
        if ($status === 'posted') {
            $pdo->prepare("UPDATE pedidos SET status = 'enviado', data_envio = COALESCE(data_envio, ?) WHERE id = ? AND status IN ('pago','em_separacao')")
                ->execute([!empty($d['posted_at']) ? $d['posted_at'] : date('Y-m-d H:i:s'), $pid]);
        } elseif ($status === 'delivered') {
            $pdo->prepare("UPDATE pedidos SET status = 'entregue', data_entrega = COALESCE(data_entrega, ?), data_envio = COALESCE(data_envio, ?) WHERE id = ? AND status IN ('pago','em_separacao','enviado')")
                ->execute([!empty($d['delivered_at']) ? $d['delivered_at'] : date('Y-m-d H:i:s'), !empty($d['posted_at']) ? $d['posted_at'] : date('Y-m-d H:i:s'), $pid]);
        }
    }
    return $n;
}

/** Sincroniza todas as etiquetas geradas que ainda não terminaram (usado pelo cron e pelo botão da Logística). */
function envio_sincronizar_todos(PDO $pdo, int $limite = 50): int
{
    envio_schema($pdo);
    $q = $pdo->prepare("SELECT * FROM pedido_envios WHERE estado = 'gerada' AND me_order_id IS NOT NULL
                        AND (me_status IS NULL OR me_status NOT IN ('delivered','canceled')) ORDER BY atualizado_em ASC LIMIT " . max(1, $limite));
    $q->execute();
    return envio_sincronizar_lote($pdo, $q->fetchAll(PDO::FETCH_ASSOC));
}

/** Cancela a etiqueta no Melhor Envio (só antes da postagem) e devolve o pedido para "pago". */
function envio_cancelar(PDO $pdo, int $pedido_id, string $motivo, ?int $uid): array
{
    $env = envio_buscar($pdo, $pedido_id);
    if (!$env || empty($env['me_order_id'])) return ['ok' => false, 'erro' => 'Este pedido não tem etiqueta.'];
    if ($env['estado'] === 'cancelada') return ['ok' => false, 'erro' => 'Etiqueta já cancelada.'];
    if (($env['me_status'] ?? '') === 'posted' || ($env['me_status'] ?? '') === 'delivered') return ['ok' => false, 'erro' => 'A etiqueta já foi postada e não pode mais ser cancelada.'];

    $r = MelhorEnvio::cancelar((string)$env['me_order_id'], $motivo !== '' ? $motivo : 'Cancelado pela loja');
    $ok = $r['erro'] === '' && !empty($r['dados'][$env['me_order_id']]['canceled']);
    if (!$ok) return ['ok' => false, 'erro' => $r['erro'] ?: 'O Melhor Envio não confirmou o cancelamento (a transportadora pode já ter sido avisada da coleta).'];

    envio_gravar($pdo, $pedido_id, ['estado' => 'cancelada', 'me_status' => 'canceled']);
    $pdo->prepare("UPDATE pedidos SET codigo_rastreio = NULL, frete_custo = NULL, status = CASE WHEN status = 'em_separacao' THEN 'pago' ELSE status END WHERE id = ?")->execute([$pedido_id]);
    envio_log($pdo, $uid, 'etiqueta_cancelada', $pedido_id, 'Etiqueta Melhor Envio cancelada: ' . $motivo);
    return ['ok' => true, 'erro' => ''];
}

/** Link público de rastreio (Correios para código no padrão dos Correios; senão, Melhor Rastreio). */
function envio_link_rastreio(?string $codigo): ?string
{
    $c = strtoupper(trim((string)$codigo));
    if ($c === '' || !preg_match('/^[A-Z0-9]{8,30}$/', $c)) return null;
    return preg_match('/^[A-Z]{2}\d{9}[A-Z]{2}$/', $c)
        ? 'https://rastreamento.correios.com.br/app/index.php?objeto=' . $c
        : 'https://melhorrastreio.com.br/rastreio/' . $c;
}
