<?php
// Minha renda (CLT): receita e despesa mês a mês, só para acompanhar a
// evolução. Cada usuário vê só a dele e nada aqui entra em contas, caixa
// ou relatórios do sistema (tabela renda_pessoal).
require_once __DIR__ . '/../includes/bootstrap.php';
exigirLogin();

$pdo = getDB();
$usuarioId = (int) usuarioAtualId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? 'salvar';
    if ($acao === 'excluir') {
        $stmt = $pdo->prepare('SELECT * FROM renda_pessoal WHERE id = ? AND usuario_id = ?');
        $stmt->execute([(int) ($_POST['id'] ?? 0), $usuarioId]);
        if ($linha = $stmt->fetch()) {
            $pdo->prepare('DELETE FROM renda_pessoal WHERE id = ?')->execute([$linha['id']]);
            registrarAtividade('renda_pessoal', 'exclusao', 'Minha renda: excluído o mês ' . date('m/Y', strtotime($linha['mes'])));
            flash('success', 'Mês excluído.');
        }
        redirect('/minha_renda.php');
    }
    $mes = preg_match('/^\d{4}-\d{2}$/', input('mes')) ? input('mes') . '-01' : null;
    $receita = paraDecimal(input('receita'));
    $despesa = paraDecimal(input('despesa'));
    if (!$mes || $receita < 0 || $despesa < 0) {
        flash('danger', 'Informe o mês e valores válidos.');
        redirect('/minha_renda.php');
    }
    $stmt = $pdo->prepare('SELECT * FROM renda_pessoal WHERE usuario_id = ? AND mes = ?');
    $stmt->execute([$usuarioId, $mes]);
    $antes = $stmt->fetch();
    // Um registro por mês: lançar de novo o mesmo mês corrige os valores.
    $pdo->prepare('INSERT INTO renda_pessoal (usuario_id, mes, receita, despesa) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE receita = VALUES(receita), despesa = VALUES(despesa)')->execute([$usuarioId, $mes, $receita, $despesa]);
    registrarAtividade('renda_pessoal', $antes ? 'edicao' : 'criacao', 'Minha renda ' . date('m/Y', strtotime($mes)) . ': '
        . ($antes ? 'receita ' . formatMoney($antes['receita']) . ' → ' . formatMoney($receita) . ', despesa ' . formatMoney($antes['despesa']) . ' → ' . formatMoney($despesa)
            : 'receita ' . formatMoney($receita) . ', despesa ' . formatMoney($despesa)));
    flash('success', 'Mês ' . date('m/Y', strtotime($mes)) . ($antes ? ' atualizado.' : ' lançado.'));
    redirect('/minha_renda.php');
}

$stmt = $pdo->prepare('SELECT * FROM renda_pessoal WHERE usuario_id = ? ORDER BY mes');
$stmt->execute([$usuarioId]);
$meses = $stmt->fetchAll();
$mesesNomes = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
$rotuloMes = fn (string $d) => $mesesNomes[(int) date('n', strtotime($d)) - 1] . '/' . date('y', strtotime($d));
$variacao = fn (float $de, float $para) => $de > 0 ? ($para - $de) / $de * 100 : null;
$pct = fn (?float $v) => $v === null ? '—' : ($v > 0 ? '+' : '') . number_format($v, 1, ',', '.') . '%';

// Indicadores: último mês, evolução no mês e desde o começo, médias dos últimos 12.
$ultimo = $meses ? end($meses) : null;
$penultimo = count($meses) > 1 ? $meses[count($meses) - 2] : null;
$primeiro = $meses[0] ?? null;
$ultimos12 = array_slice($meses, -12);
$mediaReceita = $ultimos12 ? array_sum(array_column($ultimos12, 'receita')) / count($ultimos12) : 0;
$mediaSobra = $ultimos12 ? array_sum(array_map(fn ($m) => $m['receita'] - $m['despesa'], $ultimos12)) / count($ultimos12) : 0;
$varMes = $ultimo && $penultimo ? $variacao((float) $penultimo['receita'], (float) $ultimo['receita']) : null;
$varTotal = $ultimo && $primeiro && $primeiro !== $ultimo ? $variacao((float) $primeiro['receita'], (float) $ultimo['receita']) : null;

$editar = null;
if (isset($_GET['mes']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mes'])) {
    foreach ($meses as $m) {
        if (substr($m['mes'], 0, 7) === $_GET['mes']) {
            $editar = $m;
        }
    }
}
$proximoMes = $ultimo ? date('Y-m', strtotime($ultimo['mes'] . ' +1 month')) : date('Y-m');

$pageTitle = 'Minha renda';
$pageBreadcrumb = 'Pessoal · não entra nas contas do sistema';
$activeMenu = 'minha-renda';
require __DIR__ . '/../includes/layout_header.php';
?>

<div class="kpi-cartoes">
    <div class="kpi-cartao tom-azul">
        <span class="kpi-icone"><i class="bi bi-wallet2"></i></span>
        <span class="kpi-rotulo-c">Receita <?= $ultimo ? 'de ' . $rotuloMes($ultimo['mes']) : 'do último mês' ?></span>
        <span class="kpi-valor-c"><?= formatMoney($ultimo['receita'] ?? 0) ?></span>
        <span class="kpi-qtd-c <?= $varMes > 0 ? 'valor-positivo' : ($varMes < 0 ? 'valor-negativo' : '') ?>"><?= $varMes === null ? 'lance dois meses para comparar' : $pct($varMes) . ' vs mês anterior' ?></span>
    </div>
    <div class="kpi-cartao tom-verde">
        <span class="kpi-icone"><i class="bi bi-graph-up-arrow"></i></span>
        <span class="kpi-rotulo-c">Evolução desde <?= $primeiro ? $rotuloMes($primeiro['mes']) : 'o começo' ?></span>
        <span class="kpi-valor-c <?= $varTotal > 0 ? 'valor-positivo' : ($varTotal < 0 ? 'valor-negativo' : '') ?>"><?= $pct($varTotal) ?></span>
        <span class="kpi-qtd-c"><?= $varTotal === null ? '—' : (($d = $ultimo['receita'] - $primeiro['receita']) >= 0 ? '+' : '−') . ' ' . formatMoney(abs($d)) . ' por mês' ?></span>
    </div>
    <div class="kpi-cartao tom-azul">
        <span class="kpi-icone"><i class="bi bi-bar-chart"></i></span>
        <span class="kpi-rotulo-c">Média de receita</span>
        <span class="kpi-valor-c"><?= formatMoney($mediaReceita) ?></span>
        <span class="kpi-qtd-c">últimos <?= count($ultimos12) ?> mês(es)</span>
    </div>
    <div class="kpi-cartao <?= $mediaSobra >= 0 ? 'tom-verde' : 'tom-vermelho' ?>">
        <span class="kpi-icone"><i class="bi bi-piggy-bank"></i></span>
        <span class="kpi-rotulo-c">Sobra média (receita − despesa)</span>
        <span class="kpi-valor-c <?= $mediaSobra < 0 ? 'valor-negativo' : '' ?>"><?= formatMoney($mediaSobra) ?></span>
        <span class="kpi-qtd-c">por mês</span>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-4">
        <div class="card mb-3"><div class="card-body">
            <div class="fw-semibold mb-3"><?= $editar ? 'Corrigir ' . $rotuloMes($editar['mes']) : 'Lançar mês' ?></div>
            <form method="post" class="row g-2">
                <input type="hidden" name="acao" value="salvar">
                <div class="col-12"><label class="form-label">Mês</label>
                    <input type="month" name="mes" class="form-control" required value="<?= e($editar ? substr($editar['mes'], 0, 7) : $proximoMes) ?>"></div>
                <div class="col-6"><label class="form-label">Receita (R$)</label>
                    <input type="text" name="receita" class="form-control" data-moeda inputmode="decimal" required value="<?= $editar ? formatDecimal($editar['receita']) : '' ?>" <?= $editar ? '' : 'autofocus' ?>></div>
                <div class="col-6"><label class="form-label">Despesa (R$)</label>
                    <input type="text" name="despesa" class="form-control" data-moeda inputmode="decimal" value="<?= $editar ? formatDecimal($editar['despesa']) : '' ?>"></div>
                <div class="col-12 d-flex gap-2 mt-3">
                    <?php if ($editar): ?><a href="/minha_renda.php" class="btn btn-outline-secondary">Cancelar</a><?php endif; ?>
                    <button class="btn btn-brand flex-grow-1"><i class="bi bi-check-lg"></i> <?= $editar ? 'Salvar' : 'Lançar' ?></button>
                </div>
                <div class="col-12 form-text">Lançar de novo um mês que já existe corrige os valores dele. Só você vê esta tela.</div>
            </form>
        </div></div>
    </div>

    <div class="col-xl-8">
        <div class="card mb-3"><div class="card-body">
            <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                <div class="fw-semibold">Evolução mês a mês</div>
                <div class="ms-auto d-flex gap-3 small text-muted">
                    <span><span class="legenda-linha" style="--cor: var(--cor-receita);"></span> Receita</span>
                    <span><span class="legenda-linha" style="--cor: var(--cor-despesa);"></span> Despesa</span>
                </div>
            </div>
            <?php if (count($meses) < 2): ?>
                <div class="text-center text-muted py-5">Lance pelo menos dois meses para ver o gráfico.</div>
            <?php else: ?>
                <div id="grafico-renda" class="grafico-renda" role="img" aria-label="Receita e despesa por mês"></div>
            <?php endif; ?>
        </div></div>
    </div>
</div>

<div class="painel-lista">
    <div class="table-responsive">
        <table class="table tabela-limpa align-middle mb-0">
            <thead><tr><th>Mês</th><th class="text-end">Receita</th><th class="text-end">Despesa</th><th class="text-end">Sobra</th><th class="text-end">Receita vs mês anterior</th><th class="text-end" style="width: 110px;"></th></tr></thead>
            <tbody>
            <?php if (!$meses): ?><tr><td colspan="6" class="text-center text-muted py-5">Nenhum mês lançado ainda.</td></tr><?php endif; ?>
            <?php foreach (array_reverse($meses, true) as $i => $m): $anterior = $meses[$i - 1] ?? null; $v = $anterior ? $variacao((float) $anterior['receita'], (float) $m['receita']) : null; $sobra = $m['receita'] - $m['despesa']; ?>
                <tr>
                    <td class="fw-semibold"><?= $rotuloMes($m['mes']) ?></td>
                    <td class="text-end text-num valor"><?= formatMoney($m['receita']) ?></td>
                    <td class="text-end text-num"><?= formatMoney($m['despesa']) ?></td>
                    <td class="text-end text-num <?= $sobra < 0 ? 'valor-negativo' : '' ?>"><?= formatMoney($sobra) ?></td>
                    <td class="text-end text-num <?= $v > 0 ? 'valor-positivo' : ($v < 0 ? 'valor-negativo' : 'text-muted') ?>">
                        <?php if ($v !== null): ?><i class="bi <?= $v > 0 ? 'bi-arrow-up-right' : ($v < 0 ? 'bi-arrow-down-right' : 'bi-dash') ?>"></i> <?= $pct($v) ?><?php else: ?>—<?php endif; ?></td>
                    <td class="text-end text-nowrap">
                        <a href="/minha_renda.php?mes=<?= e(substr($m['mes'], 0, 7)) ?>" class="btn-icone d-inline-flex align-items-center justify-content-center" title="Corrigir"><i class="bi bi-pencil"></i></a>
                        <form method="post" class="d-inline" onsubmit="return confirm('Excluir <?= $rotuloMes($m['mes']) ?>?');"><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
                            <button class="btn-icone perigo" title="Excluir"><i class="bi bi-trash3"></i></button></form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (count($meses) >= 2): ?>
<script>
// Linhas de receita e despesa por mês, com cruz e dica ao passar o mouse.
(function () {
    const dados = <?= json_encode(array_map(fn ($m) => ['mes' => $rotuloMes($m['mes']), 'receita' => (float) $m['receita'], 'despesa' => (float) $m['despesa']], $meses), JSON_UNESCAPED_UNICODE) ?>;
    const caixa = document.getElementById('grafico-renda');
    const reais = (v) => v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    const curto = (v) => Math.abs(v) >= 1000 ? 'R$ ' + (v / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' mil' : reais(v);
    const NS = 'http://www.w3.org/2000/svg';
    const el = (tag, at = {}, pai) => { const n = document.createElementNS(NS, tag); Object.entries(at).forEach(([k, v]) => n.setAttribute(k, v)); if (pai) pai.appendChild(n); return n; };

    function desenhar() {
        caixa.innerHTML = '';
        const L = caixa.clientWidth, A = 280, m = { t: 16, r: 84, b: 28, l: 64 };
        const w = L - m.l - m.r, h = A - m.t - m.b;
        // Topo do eixo em número redondo (4 faixas iguais).
        const bruto = (Math.max(...dados.map((d) => Math.max(d.receita, d.despesa))) * 1.08 || 1) / 4;
        const ordem = Math.pow(10, Math.floor(Math.log10(bruto)));
        const maximo = [1, 2, 2.5, 5, 10].map((f) => f * ordem).find((p) => p >= bruto) * 4;
        const x = (i) => m.l + (dados.length === 1 ? w / 2 : i * w / (dados.length - 1));
        const y = (v) => m.t + h - v / maximo * h;
        const svg = el('svg', { width: L, height: A, viewBox: `0 0 ${L} ${A}` }, caixa);
        for (let k = 0; k <= 4; k++) {
            const v = maximo / 4 * k;
            el('line', { x1: m.l, x2: m.l + w, y1: y(v), y2: y(v), class: 'grade' }, svg);
            el('text', { x: m.l - 8, y: y(v) + 4, 'text-anchor': 'end', class: 'eixo' }, svg).textContent = curto(v);
        }
        const passo = Math.max(1, Math.ceil(dados.length / Math.max(2, Math.floor(w / 60))));
        dados.forEach((d, i) => { if (i % passo === 0 || i === dados.length - 1) el('text', { x: x(i), y: A - 8, 'text-anchor': 'middle', class: 'eixo' }, svg).textContent = d.mes; });
        [['despesa', 'var(--cor-despesa)'], ['receita', 'var(--cor-receita)']].forEach(([s, cor]) => {
            el('path', { d: dados.map((d, i) => (i ? 'L' : 'M') + x(i) + ' ' + y(d[s])).join(' '), fill: 'none', stroke: cor, 'stroke-width': 2, 'stroke-linejoin': 'round' }, svg);
            const u = dados[dados.length - 1];
            el('circle', { cx: x(dados.length - 1), cy: y(u[s]), r: 4, fill: cor, stroke: 'var(--surface)', 'stroke-width': 2 }, svg);
            el('text', { x: x(dados.length - 1) + 8, y: y(u[s]) + 4, class: 'rotulo-fim' }, svg).textContent = curto(u[s]);
        });
        // Cruz + dica
        const cruz = el('line', { y1: m.t, y2: m.t + h, class: 'cruz', visibility: 'hidden' }, svg);
        const dica = document.createElement('div');
        dica.className = 'grafico-dica';
        dica.hidden = true;
        caixa.appendChild(dica);
        const alvo = el('rect', { x: m.l - 10, y: 0, width: w + 20, height: A, fill: 'transparent' }, svg);
        function mostrar(i) {
            const d = dados[i], ant = dados[i - 1];
            cruz.setAttribute('x1', x(i)); cruz.setAttribute('x2', x(i)); cruz.setAttribute('visibility', 'visible');
            const v = ant && ant.receita > 0 ? (d.receita - ant.receita) / ant.receita * 100 : null;
            dica.innerHTML = `<strong>${d.mes}</strong><div><span class="ponto" style="background: var(--cor-receita)"></span> Receita ${reais(d.receita)}</div>`
                + `<div><span class="ponto" style="background: var(--cor-despesa)"></span> Despesa ${reais(d.despesa)}</div>`
                + `<div class="text-muted">Sobra ${reais(d.receita - d.despesa)}${v === null ? '' : ' · receita ' + (v > 0 ? '+' : '') + v.toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + '%'}</div>`;
            dica.hidden = false;
            dica.style.left = Math.min(x(i) + 12, L - dica.offsetWidth - 4) + 'px';
            dica.style.top = '8px';
        }
        alvo.addEventListener('mousemove', (ev) => {
            const px = ev.clientX - svg.getBoundingClientRect().left;
            mostrar(Math.max(0, Math.min(dados.length - 1, Math.round((px - m.l) / (w / Math.max(1, dados.length - 1))))));
        });
        alvo.addEventListener('mouseleave', () => { dica.hidden = true; cruz.setAttribute('visibility', 'hidden'); });
    }
    desenhar();
    window.addEventListener('resize', desenhar);
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout_footer.php'; ?>
