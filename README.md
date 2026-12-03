# Alto Jordão — E-commerce de Vestuário

Loja virtual de vestuário feita do zero em **PHP puro** (sem frameworks): da vitrine ao pagamento, pós-venda, logística e gestão financeira, com painel administrativo completo, relatórios exportáveis e implantação em Docker.

> Projeto de portfólio em desenvolvimento ativo, em ambiente de testes (sandbox de Mercado Pago, PagBank e Melhor Envio).

## Destaques técnicos

- **Regras de negócio no servidor.** Preço, cupom, desconto e frete são sempre recalculados no servidor (`loja_helpers.php` é a fonte única de verdade); o valor exibido no navegador é apenas conferido.
- **Pagamentos resilientes.** Mercado Pago como principal e PagBank como fallback automático; webhooks que reconsultam o gateway e fazem transições de status idempotentes (o mesmo aviso duas vezes não duplica cobrança nem baixa de estoque).
- **Etiqueta e rastreio pelo Melhor Envio.** Na Logística o administrador compra a etiqueta do pedido (carrinho → compra com o saldo da carteira → geração), imprime, cancela antes da postagem e acompanha o rastreio; o código aparece para o cliente nos detalhes do pedido.
- **Frete com cotação real e plano B.** Melhor Envio com cache de sessão e tabela própria de fallback; o painel mostra o motivo exato quando a cotação falha.
- **Financeiro de verdade.** DRE com margem de contribuição, lucro líquido e ponto de equilíbrio; custo, taxa e frete são gravados como *snapshot* no momento da compra.
- **Relatórios exportáveis.** 11 relatórios em CSV (Excel) e em arquivo criptografado AES com verificação de integridade, com log de auditoria e dados de custo restritos ao superadmin.
- **Segurança em camadas.** Senhas com bcrypt, CSRF em todas as ações de escrita, limite de tentativas de login (por e-mail e por IP), upload de imagens validado pelo conteúdo, webhooks com assinatura, cookies de sessão endurecidos e cabeçalhos HTTP de proteção; segredos fora do Git (`.env`). Detalhes na seção [Segurança](#segurança).
- **Implantação reproduzível.** Docker Compose para teste local e para produção, com HTTPS automático (Caddy), volumes persistentes e script de backup.

---

## Stack

- **Backend:** PHP 8+ (PDO), sem Laravel/Symfony
- **Banco:** MySQL / MariaDB
- **Frontend:** HTML5, CSS3 e JavaScript puro
- **Senhas:** bcrypt
- **Relatórios criptografados:** AES-256-CBC (`.ajenc`)
- **Infraestrutura:** Docker, Docker Compose, Apache, Caddy

---

## Como rodar

### Opção 1 — Docker (recomendado)

Requer Docker com Docker Compose.

```bash
cp .env.docker.example .env        # preencha DB_ROOT_PASS e DB_PASS
docker compose up -d --build       # site em http://localhost:8080
docker compose exec web php criar_superadmin.php "Seu Nome" voce@email.com
```

- O banco é criado a partir de `docker/db/01-schema.sql` (**só estrutura**, sem dados).
- Scripts `.sql` em `docker/db/` rodam em ordem alfabética **apenas na primeira criação** do banco. Para recriar do zero: `docker compose down -v && docker compose up -d --build` (apaga os dados).
- Se quiser dados de demonstração, coloque um `02-dados-demo.sql` em `docker/db/` antes de criar o banco (ele é ignorado pelo Git). O arquivo precisa estar legível para o contêiner (`chmod 644`).
- Fotos de produtos, marcas, devoluções e relatórios ficam em volumes e sobrevivem a rebuilds.
- Cadastre produtos e categorias pelo painel administrativo.

### Opção 2 — XAMPP (desenvolvimento)

1. Coloque o projeto em `htdocs/alto_jordao/` e inicie Apache + MySQL.
2. Crie o banco `alto_jordao` e importe `docker/db/01-schema.sql`.
3. Copie `code/.env.example` para `code/.env` e preencha os valores.
4. Crie o administrador: `php code/criar_superadmin.php "Seu Nome" voce@email.com`.
5. Acesse `http://localhost/alto_jordao/code/index.php`.

O sistema também **cria e ajusta algumas tabelas e colunas sozinho** (schema autocorretivo), o que facilita atualizar uma base existente. Em produção, com o banco criado a partir do `01-schema.sql` atual, defina `SCHEMA_AUTO=0` para desligar esse comportamento.

---

## Configuração (`.env`)

Segredos **nunca** vão para o Git: ficam em `.env` (ignorado pelo `.gitignore` e bloqueado no Apache). Modelos: `code/.env.example` (XAMPP) e `.env.docker.example` (Docker).

| Grupo | Variáveis |
|---|---|
| Banco | `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` (no Docker: `DB_ROOT_PASS`, `DB_NAME`, `DB_USER`, `DB_PASS`) |
| Site | `SITE_URL` (usada em redirects e webhooks), `WEB_PORT` e `DOMINIO` (Docker) |
| PagBank / PagSeguro | `PS_SANDBOX`, `PS_TOKEN`, `PS_PUBLIC_KEY` |
| Mercado Pago | `MP_SANDBOX`, `MP_ACCESS_TOKEN`, `MP_PUBLIC_KEY`, `MP_WEBHOOK_SECRET` (assinatura do webhook) |
| Melhor Envio | `MELHORENVIO_TOKEN`, `MELHORENVIO_SANDBOX`, `MELHORENVIO_EMAIL`, `MELHORENVIO_ETIQUETA_PUBLICA` (opcional: link de impressão público em vez de privado) |
| Alertas | `ALERTAS_CHAVE` (opcional, para rodar a análise por URL) |
| Segurança | `CSP_MODO` (`report` observa, `enforce` bloqueia, `off`), `MFA_CHAVE` (cifra os segredos do 2FA; sem ela o 2FA fica desligado), `MFA_OBRIGATORIO` (padrão `admin,superadmin`), `WEBHOOK_EXIGIR_ASSINATURA` (padrão: exige quando `SITE_URL` é https), `SCHEMA_AUTO` (`0` desliga a criação/ajuste automático de tabelas), `SESSION_COOKIE_SECURE` (Docker de produção) |

Sem as chaves de um gateway, o pedido é registrado mas **o pagamento real não é processado**. Use sempre chaves de **sandbox** nos testes.

> Se algum token já foi exposto, **revogue-o no painel do provedor** e gere outro — apagar do Git não basta.

---

## Pagamentos

| Gateway | Papel |
|---|---|
| **Mercado Pago** | Principal |
| **PagSeguro / PagBank** | Fallback automático |

- Cartão é tokenizado no navegador; o servidor tenta o Mercado Pago e, se falhar, aciona o PagSeguro.
- **PIX** tem 5% de desconto (sobre os produtos, não sobre o frete), calculado no servidor.
- **Webhooks** (`webhook_mp.php`, `webhook_ps.php`) reconsultam o gateway antes de mudar o status do pedido, com transições idempotentes. Cadastre nos painéis dos gateways a URL pública do seu domínio.
- **Assinatura dos webhooks:** Mercado Pago (`x-signature`, HMAC com `MP_WEBHOOK_SECRET`) e PagBank (`x-authenticity-token`). Quando o `SITE_URL` é https, notificações sem assinatura válida são recusadas.
- Cancelamento manual de pedido devolve estoque e cupom.

---

## Frete

- **Melhor Envio (cotação real):** `POST /api/v2/me/shipment/calculate`, sandbox ou produção via `.env`. Usa peso e dimensões por produto, com valores padrão configuráveis, e cache de sessão de 15 min.
- **Tabela própria (fallback):** preços por zona (mesmo estado / mesma região / demais) para PAC, SEDEX e Jadlog, editáveis em Configurações → Frete. Entra quando o Melhor Envio falha, se o fallback estiver ligado.
- Interruptores por transportadora, frete fixo e frete grátis por valor mínimo (zera apenas a opção mais barata).
- **Etiqueta (`envio_pedido.php`, `envio_helpers.php`):** `POST /me/cart` → `/me/shipment/checkout` → `/generate` → `/print` → `/tracking` → `/cancel`. Cada passo fica gravado em `pedido_envios`, então uma falha no meio é retomada sem pagar duas vezes. Só administradores compram e cancelam (gasta saldo); o valor pago só aparece para o superadmin. Sem chave de NF-e a etiqueta vai como envio não comercial (declaração de conteúdo); com a chave de 44 dígitos vai como comercial. Dados do remetente em Configurações → Frete.
- **Rastreio:** postada → pedido "enviado"; entregue → "entregue". Atualiza pelo botão da Logística ou pelo agendador: `php sincronizar_rastreio.php` (a cada 30–60 min no cron do servidor).
- Diagnóstico do Melhor Envio no painel (token, CEP de origem, último resultado, erro por serviço) e botão "Testar conexão".

---

## Funcionalidades

**Cliente:** cadastro (senha forte exigida) e login com botão de mostrar/ocultar senha (ícone de olho), categorias, coleções e marcas, busca, carrinho, favoritos, checkout (PIX, cartão, boleto) com frete por CEP (ViaCEP), acompanhamento de pedidos, avaliações, solicitação de devolução e **Central de ajuda com formulário de contato**.

**Administrador:** produtos (com peso e dimensões; produto com vendas é **arquivado** em vez de apagado, preservando o histórico de pedidos, e o sem vendas é excluído de vez), categorias, marcas, coleções, estoque, pedidos, devoluções, cupons, logística, avaliações, **mensagens dos clientes**, logs e auditoria.

**Financeiro:** DRE completo — receita − devoluções − CMV − taxa do gateway − impostos − frete − embalagem = margem de contribuição − despesas fixas rateadas = lucro líquido, com ponto de equilíbrio. Despesas fixas em `admin_despesas.php`. Parâmetros fiscais e financeiros são **exclusivos do superadmin**.

**Alertas:** estoque crítico e outros avisos, **configuráveis por administrador**, com selo na barra lateral e **pop-up na tela** (o motivo, se for um alerta, ou "Você tem N alertas"), que cada admin pode desligar em Configurações de Alertas. Não depende de cron.

**Superadmin:** usuários e permissões granulares, configurações da plataforma, bloqueio de IPs/países proteção contra força bruta no login e **verificação em duas etapas (2FA)**.

---

## Relatórios e exportação

Em **Admin → Exportar Relatórios** (`admin_exportar.php`): prévia na tela (até 100 linhas) e download em CSV, aberto direto no Excel ou Planilhas (UTF-8, separador `;`, números no formato brasileiro, proteção contra injeção de fórmulas).

| Grupo | Relatórios |
|---|---|
| Estoque e produtos | Estoque atual, reposição sugerida, produtos parados, ranking de produtos vendidos |
| Clientes, cupons e devoluções | Melhores clientes, novos cadastros, desempenho de cupons, devoluções e trocas, devoluções por motivo |
| Pedidos e financeiro | Pedidos do período, resumo financeiro (DRE) |

- **Acesso:** admin e superadmin exportam; colunas de custo, lucro e margem e o resumo financeiro aparecem **só para o superadmin**.
- **Criptografados:** todos os relatórios também podem ser gerados em arquivo `.ajenc` protegido por senha (AES) em `gerar_relatorio_criptografado.php` e abertos em `descriptografar_relatorio.php`, com verificação de integridade SHA-256.
- Cada exportação fica registrada em `logs_sistema`.
- Os relatórios ficam definidos em `relatorios_catalogo.php`; para criar outro, basta adicionar uma entrada ao catálogo.

---

## Estrutura

```
.
├── code/                                    # aplicação PHP
│   ├── index.php, produto.php, checkout.php, ajuda.php, ...   # loja
│   ├── admin_*.php, sidebar.php             # painel administrativo
│   ├── config.php, env.php                  # banco e leitura do .env
│   ├── loja_helpers.php                     # cupom, frete, totais (fonte única)
│   ├── frete_helpers.php, melhorenvio.php   # cotação de frete e API do Melhor Envio
│   ├── envio_helpers.php, envio_pedido.php  # etiqueta: compra, impressão, rastreio, cancelamento
│   ├── sincronizar_rastreio.php             # rastreio automático (cron, só terminal)
│   ├── financeiro_helpers.php               # DRE e configurações financeiras
│   ├── pedido_helpers.php                   # transições de status
│   ├── alertas_helpers.php, api_alertas.php # motor de alertas e pop-up
│   ├── contato_helpers.php                  # formulário "Fale conosco"
│   ├── relatorios_catalogo.php              # catálogo de relatórios
│   ├── pagseguro.php, mercadopago.php, webhook_*.php
│   ├── Permissoes.php, CriptografiaAES.php
│   ├── csp_helpers.php, csp_report.php, admin_csp.php  # Content-Security-Policy (observação)
│   ├── mfa_helpers.php, login_2fa.php       # 2FA (TOTP), segunda etapa do login
│   ├── seguranca_conta.php, resetar_2fa.php # ativação do 2FA e reset por terminal
│   ├── csrf_helpers.php                     # token CSRF (formulários, links e fetch)
│   ├── upload_helpers.php                   # upload seguro de imagens
│   ├── ratelimit_helpers.php                # limite de tentativas (login, cadastro, avaliação)
│   ├── entrada_helpers.php                  # saneamento de filtros vindos da URL
│   └── criar_superadmin.php                 # cria o 1º admin (só linha de comando)
├── docker/
│   ├── db/01-schema.sql                     # esquema do banco (só estrutura, inclui login_tentativas)
│   ├── caddy/Caddyfile                      # HTTPS automático
│   ├── php/                                 # php.ini e Apache para o contêiner
│   └── backup.sh                            # backup do banco e dos uploads
├── Dockerfile, docker-compose.yml, docker-compose.prod.yml
└── .env.docker.example
```

---

## Docker em produção

**HTTPS automático (Caddy + Let's Encrypt)**

1. No servidor, preencha o `.env` com `DOMINIO=loja.seudominio.com.br` e `SITE_URL=https://loja.seudominio.com.br`. Use chaves de produção e `PS_SANDBOX=false` só quando for vender de verdade.
2. Aponte o DNS do domínio para o IP do servidor e libere as portas 80 e 443.
3. `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build`
4. Crie o administrador com `docker compose exec web php criar_superadmin.php "Seu Nome" voce@sualoja.com.br`.
5. Cadastre nos gateways as URLs de webhook com o seu domínio.

Em produção, **não** copie o `02-dados-demo.sql`: o banco deve nascer só com a estrutura.

**Backup:** `sh docker/backup.sh` gera `backups/AAAAMMDD-HHMM/` com o banco (`banco.sql.gz`) e os arquivos enviados (`uploads.tar.gz`). Agende no cron do servidor e guarde uma cópia fora dele. Restaurar o banco:

```bash
gunzip -c banco.sql.gz | docker compose exec -T db sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"'
```

**Atualizar o site:** `git pull && docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build` (os dados não são tocados).

---

## Segurança

**Autenticação e sessão**
- **2FA (TOTP) no painel:** código de 6 dígitos de Google Authenticator, Authy, Microsoft Authenticator etc., em PHP puro (sem biblioteca de 2FA e sem e-mail). Obrigatório para admin e superadmin (`MFA_OBRIGATORIO`); opcional para gerente e operador. Ativação em **Segurança da conta** (`seguranca_conta.php`), com QR code desenhado no próprio navegador. O segredo fica cifrado (AES-256-GCM) no banco; cada código só vale uma vez; tolerância de ±30 s; 8 códigos de recuperação de uso único; tentativas limitadas. Quem perdeu o celular: o superadmin zera o 2FA em Administradores, ou o servidor roda `php resetar_2fa.php email` (para o próprio superadmin). Sessões anteriores ao 2FA são encerradas.
- Senhas com bcrypt; senhas antigas em texto puro são convertidas no primeiro login. Cadastro exige senha forte e não revela se o e-mail já existe.
- **Limite de tentativas:** 5 falhas por e-mail em 15 min bloqueiam o login (e 20 por IP); cadastros e avaliações também têm limite por IP. E-mails ficam gravados só como hash em `login_tentativas`.
- Sessão renovada (`session_regenerate_id`) no login e no cadastro; cookie `HttpOnly`, `SameSite=Lax` e `Secure` em https; expiração por inatividade de 2 h.

**Requisições e entradas**
- **CSRF** em todas as ações de escrita do painel e da loja, inclusive exclusões feitas por link (`csrf_helpers.php`); campo-isca e limite por IP no formulário de contato.
- **Upload de imagens:** tipo conferido pelo conteúdo, extensão e nome escolhidos pelo servidor, limite de 5 MB e execução de PHP bloqueada na pasta `img/`.
- Filtros vindos da URL são saneados contra XSS refletido; consultas SQL parametrizadas.

**Infraestrutura**
- **Content-Security-Policy em modo observação** (`csp_helpers.php`): o navegador não bloqueia nada, mas avisa `csp_report.php` do que seria bloqueado (domínios fora da lista, scripts inline). O superadmin vê o resultado em **Política de segurança** (`admin_csp.php`). Já valem `object-src 'none'`, `base-uri`, `frame-ancestors` e listas fechadas de domínios para fontes, imagens, conexões, frames e formulários. Próximas etapas: nonce nos scripts e remoção dos `onclick`; depois `CSP_MODO=enforce`.
- Cabeçalhos `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` e HSTS (em https); Caddy oculta o cabeçalho `Server`.
- Erros de banco vão para o log do servidor; o visitante vê só uma mensagem genérica.
- Segredos fora do repositório; Apache bloqueia `.env`, `.sql`, `.log`, `.ajenc` e similares.
- A Logística muda status por POST com CSRF (antes era um link GET) e só aceita status válidos.
- Permissões por nível (cliente, admin, superadmin) e dados de custo restritos ao superadmin; relatórios sensíveis podem ser exportados criptografados.

**Antes de ir para produção:** gerar e guardar `MFA_CHAVE` (e ativar o 2FA de cada admin), preencher `MP_WEBHOOK_SECRET`, usar chaves reais só no servidor, ativar HTTPS, considerar `SCHEMA_AUTO=0`, testar o bloqueio após 5 senhas erradas e conferir os cabeçalhos com `curl -I`.

---

## Status

Em desenvolvimento ativo, em ambiente de testes.

**Próximos passos de segurança:** CSP — nonce nos scripts, trocar `onclick` por `addEventListener` e ativar o bloqueio.

**Ainda não implementado:** envio de e-mail automático pelo servidor (SMTP); credenciais reais de produção dos gateways.