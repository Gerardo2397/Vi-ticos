<?php
session_start();
if (empty($_SESSION['active'])) {
  header('Location: ../index.php');
  exit;
}

$idUsuario = (int)($_SESSION['id_usuario'] ?? 0);
$idRol     = (int)($_SESSION['id_rol'] ?? 0);

require_once dirname(__DIR__) . '/conexion.php';
$conexion->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/* ---------- FOTO (igual que en otras páginas) ---------- */
$avatarDefault = '/Connect/assets/images/avatar.png';
$avatarUrl     = $_SESSION['foto'] ?? null;

if (!function_exists('str_starts_with')) {
  function str_starts_with($h, $n) { return substr($h,0,strlen($n))===$n; }
}
if (!$avatarUrl) {
  $stmt = $conexion->prepare("SELECT foto FROM usuarios WHERE id_usuario = ? LIMIT 1");
  $stmt->execute([$idUsuario]);
  if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $f = trim((string)$row['foto']);
    if ($f !== '') {
      if (preg_match('#^https?://#i', $f) || str_starts_with($f,'/')) {
        $avatarUrl = $f;
      } else {
        $UPLOAD_BASE_URL = '/Connect/uploads/';
        $fs = rtrim($_SERVER['DOCUMENT_ROOT'],'/') . $UPLOAD_BASE_URL . ltrim($f,'/');
        $avatarUrl = is_file($fs) ? ($UPLOAD_BASE_URL . ltrim($f,'/')) : $avatarDefault;
      }
    }
  }
}
if (!$avatarUrl) $avatarUrl = $avatarDefault;

/* ---------- DATA: anticipos del usuario (aprobados/en revisión) ---------- */
$sqlAnt = "
  SELECT
    r.id_reporte,
    DATE_FORMAT(r.fecha_inicio,'%d/%m/%Y') AS fi,
    DATE_FORMAT(r.fecha_fin,  '%d/%m/%Y') AS ff,
    COALESCE(e.empresa,'') AS empresa,
    r.lugar, r.cliente,
    CASE 
      WHEN r.final IS NOT NULL AND r.final <> 0 THEN r.final
      ELSE CAST(REPLACE(REPLACE(REPLACE(r.total,' ',''),',','.'), '..','.') AS DECIMAL(12,2))
    END AS monto
  FROM reporte r
  LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
  WHERE r.id_usuario = :uid
    AND r.id_estado_anticipo IN (1,2)   -- Aprobado o En revisión
  ORDER BY r.id_reporte DESC
";
$stAnt = $conexion->prepare($sqlAnt);
$stAnt->execute([':uid'=>$idUsuario]);
$anticipos = $stAnt->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Tipos de gasto ---------- */
$tipos = $conexion->query("SELECT id_tipo_gasto, tipo_gasto FROM tipo_gasto ORDER BY tipo_gasto")->fetchAll(PDO::FETCH_ASSOC);

/* ---------- KPIs rápidos (últimos 90 días) ---------- */
$stKpi = $conexion->prepare("
  SELECT
    SUM(CASE WHEN id_estado_anticipo=4 THEN 1 ELSE 0 END) AS comprobados,
    SUM(CASE WHEN id_estado_anticipo IN (1,2) THEN 1 ELSE 0 END) AS pendientes,
    COUNT(*) AS total
  FROM reporte
  WHERE id_usuario = :uid
    AND fecha_creacion >= DATE_SUB(NOW(), INTERVAL 90 DAY)
");
$stKpi->execute([':uid'=>$idUsuario]);
$kpi = $stKpi->fetch(PDO::FETCH_ASSOC) ?: ['comprobados'=>0,'pendientes'=>0,'total'=>0];
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Comprobación de Gastos</title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <meta name="description" content="Comprobación de Gastos">
  <meta name="keywords" content="viaticos, comprobacion">
  <meta name="author" content="Phoenixcoded" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">

  <!-- Bootstrap-like extras -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.css"/>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11.12.4/dist/sweetalert2.min.css"/>

  <style>
    .card-soft {border:0; border-radius:1rem; box-shadow:0 10px 28px rgba(0,0,0,.07);}
    .kpi-card{border:0;border-radius:1rem;box-shadow:0 8px 24px rgba(0,0,0,.06)}
    .kpi-num{font-size:1.6rem;font-weight:700}
    .subtle{color:#6c757d}
    .gasto-card{border:1px dashed #dfe3e7;border-radius:.8rem;padding:1rem;margin-bottom:.8rem;background:#fbfcfd}
    .gasto-actions{gap:.5rem}
    .sticky-summary{position: sticky; top: 1rem;}
    .badge-soft{background:#f3f5f7;border:1px solid #e9ecef;color:#495057}
    .upload-hint{font-size:.85rem; color:#6c757d}
    .tab-pill .nav-link{border-radius:999px}
    .kv{display:flex; justify-content:space-between; padding:.35rem 0}
    /* ===== OCR / UX ===== */
    .gasto-card { position: relative; }
    .gasto-card.is-ocring { opacity: .85; }
    .gasto-card.is-ocring *:is(input, select, button) { pointer-events: none; }

    .ocr-overlay{
      position:absolute; inset:0;
      background:rgba(255,255,255,.85);
      display:flex; flex-direction:column; align-items:center; justify-content:center;
      border-radius:.8rem; text-align:center; padding:1rem;
      z-index: 2;
      border:1px dashed #dfe3e7;
    }
    .ocr-spinner{
      width:40px;height:40px;border-radius:50%;
      border:3px solid #c7d2fe; border-top-color:#4f46e5;
      animation:spin 1s linear infinite; margin-bottom:.75rem;
    }
    @keyframes spin{to{transform:rotate(360deg)}}

    .ocr-progress{
      width: 80%; height: 6px; background:#eef2ff; border-radius:999px;
      overflow:hidden; margin:.5rem auto 0;
    }
    .ocr-bar{ height:100%; width:0%; background:#4f46e5; transition:width .2s ease; }

    .review-notice{
      display:none; /* se muestra dinámicamente */
      background:linear-gradient(90deg,#0ea5e9 0%, #38bdf8 100%);
      color:#fff; border-radius:1rem; padding:1rem 1.25rem; margin-bottom:1rem;
      box-shadow:0 10px 28px rgba(14,165,233,.25); align-items:center; gap:.75rem;
    }
    .review-notice .icon{
      width:36px;height:36px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;
      background:rgba(255,255,255,.18);
    }
    .review-notice .title{font-weight:700}
    .review-notice .subtitle{opacity:.95; font-size:.9rem}
  </style>
</head>
<body>
  <!-- Preloader -->
  <div class="loader-bg"><div class="loader-track"><div class="loader-fill"></div></div></div>

  <!-- Nav -->
  <?php include "assets/nav.php" ?>

  <!-- Main -->
  <div class="pcoded-main-container">
    <div class="pcoded-content">

      <!-- Encabezado -->
      <div class="page-header">
        <div class="page-block">
          <div class="row align-items-center">
            <div class="col-md-12">
              <div class="page-header-title">
                <h5 class="m-b-10">Comprobación de Gastos</h5>
              </div>
              <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="index.php"><i class="feather icon-home"></i></a></li>
                <li class="breadcrumb-item">Viáticos</li>
                <li class="breadcrumb-item"><a href="#!">Comprobación</a></li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      <!-- KPIs -->
      <div class="row">
        <div class="col-md-4 mb-3">
          <div class="card kpi-card">
            <div class="card-body">
              <div class="subtle">Comprobados (90 días)</div>
              <div class="kpi-num text-secondary"><?= (int)$kpi['comprobados'] ?></div>
            </div>
          </div>
        </div>
        <div class="col-md-4 mb-3">
          <div class="card kpi-card">
            <div class="card-body">
              <div class="subtle">Pendientes (90 días)</div>
              <div class="kpi-num text-info"><?= (int)$kpi['pendientes'] ?></div>
            </div>
          </div>
        </div>
        <div class="col-md-4 mb-3">
          <div class="card kpi-card">
            <div class="card-body">
              <div class="subtle">Solicitudes totales (90 días)</div>
              <div class="kpi-num"><?= (int)$kpi['total'] ?></div>
            </div>
          </div>
        </div>
      </div>

      <!-- Tabs -->
      <ul class="nav nav-pills mb-3 tab-pill" id="pills-tab" role="tablist">
        <li class="nav-item mr-2" role="presentation">
          <a class="nav-link active" id="pills-anticipo-tab" data-toggle="pill" href="#pills-anticipo" role="tab" aria-controls="pills-anticipo" aria-selected="true">
            <i class="feather icon-briefcase"></i> Con anticipo
          </a>
        </li>
        <li class="nav-item" role="presentation">
          <a class="nav-link" id="pills-sin-tab" data-toggle="pill" href="#pills-sin" role="tab" aria-controls="pills-sin" aria-selected="false">
            <i class="feather icon-file-text"></i> Sin anticipo
          </a>
        </li>
      </ul>

<div id="reviewNotice" class="review-notice" role="status" aria-live="polite">
  <span class="icon"><i class="feather icon-info"></i></span>
  <div>
    <div class="title">Revisa la información detectada</div>
    <div class="subtitle">Los campos se llenan automaticamente, pero te pedimos verificar y ajustar lo que haga falta para asegurar datos correctos.</div>
  </div>
</div>

      <div class="tab-content" id="pills-tabContent">
        <!-- ============================ CON ANTICIPO ============================ -->
        <div class="tab-pane fade show active" id="pills-anticipo" role="tabpanel" aria-labelledby="pills-anticipo-tab">
          <div class="row">
            <div class="col-lg-8">
              <div class="card card-soft mb-3">
                <div class="card-body">
                  <h6 class="mb-3">1) Selecciona tu anticipo</h6>
                  <div class="form-row">
                    <div class="form-group col-md-12">
                      <label>Anticipo</label>
                      <select id="sel_anticipo" class="form-control">
                        <option value="">— Elige folio —</option>
                        <?php foreach ($anticipos as $a): 
                          $label = "#{$a['id_reporte']} · {$a['empresa']} · {$a['fi']}–{$a['ff']}";
                          $monto = number_format((float)$a['monto'],2,'.','');
                        ?>
                          <option 
                            value="<?= (int)$a['id_reporte'] ?>"
                            data-monto="<?= htmlspecialchars($monto) ?>"
                            data-rango="<?= htmlspecialchars($a['fi'].' - '.$a['ff']) ?>"
                            data-lugar="<?= htmlspecialchars($a['lugar']) ?>"
                            data-cliente="<?= htmlspecialchars($a['cliente']) ?>"
                            data-empresa="<?= htmlspecialchars($a['empresa']) ?>"
                          >
                            <?= htmlspecialchars($label) ?> — $<?= number_format($a['monto'],2,'.',',') ?> MXN
                          </option>
                        <?php endforeach; ?>
                      </select>
                      <small class="subtle d-block mt-1">
                        Se muestran anticipos <strong>Aprobados</strong> o <strong>En revisión</strong>.
                      </small>
                    </div>
                  </div>

                  <hr class="my-3">

                  <h6 class="mb-3">2) Captura tus comprobantes</h6>
                  <div id="gastosWrap" class="mb-2"></div>

                  <button type="button" id="btnAddGasto" class="btn btn-outline-primary btn-sm">
                    <i class="feather icon-plus-circle"></i> Agregar gasto
                  </button>

                  <div class="upload-hint mt-2">
                    Puedes subir <strong>PDF o imágenes</strong>; intentaremos leer fecha, concepto y totales automáticamente (OCR).
                  </div>

                  <hr class="my-3">

                  <div class="form-group">
                    <label>Notas/Comentarios</label>
                    <textarea id="notas_con" class="form-control" rows="2" placeholder="Detalles relevantes para Finanzas..."></textarea>
                  </div>
                </div>
              </div>

              <div class="card card-soft">
                <div class="card-body d-flex justify-content-between">
                  <button type="button" class="btn btn-light" id="btnLimpiarCon">
                    <i class="feather icon-rotate-ccw"></i> Limpiar
                  </button>
                  <button type="button" class="btn btn-primary" id="btnGuardarCon">
                    <i class="feather icon-save"></i> Guardar comprobación
                  </button>
                </div>
              </div>
            </div>

            <div class="col-lg-4">
              <div class="card card-soft sticky-summary">
                <div class="card-body">
                  <h6 class="mb-3">Resumen</h6>
                  <div class="kv"><span class="subtle">Anticipo</span><span id="resAnt">$0.00 MXN</span></div>
                  <div class="kv"><span class="subtle">Comprobado</span><span id="resComp">$0.00 MXN</span></div>
                  <div class="kv"><span class="subtle">Diferencia</span><span id="resDiff" class="badge badge-soft">—</span></div>
                  <hr>
                  <div class="kv"><span class="subtle">Empresa</span><span id="resEmp">—</span></div>
                  <div class="kv"><span class="subtle">Rango</span><span id="resRan">—</span></div>
                  <div class="kv"><span class="subtle">Lugar</span><span id="resLug">—</span></div>
                  <div class="kv"><span class="subtle">Cliente</span><span id="resCli">—</span></div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- ============================ SIN ANTICIPO ============================ -->
        <div class="tab-pane fade" id="pills-sin" role="tabpanel" aria-labelledby="pills-sin-tab">
          <div class="row">
            <div class="col-lg-8">
              <div class="card card-soft mb-3">
                <div class="card-body">
                  <h6 class="mb-3">1) Datos del viaje</h6>
                  <div class="form-row">
                    <div class="form-group col-md-4">
                      <label>Empresa *</label>
                      <select id="sin_empresa" class="form-control">
                        <option value="">— Selecciona —</option>
                        <?php
                          $emps = $conexion->query("SELECT id_empresa, empresa FROM empresa ORDER BY empresa")->fetchAll(PDO::FETCH_ASSOC);
                          foreach($emps as $e){
                            echo '<option value="'.(int)$e['id_empresa'].'">'.htmlspecialchars($e['empresa']).'</option>';
                          }
                        ?>
                      </select>
                    </div>
                    <div class="form-group col-md-4">
                      <label>Fecha inicio *</label>
                      <?php
                        $hoy = date('Y-m-d');
                        $hace90 = date('Y-m-d', strtotime('-90 days'));
                        ?>
                        <input type="date" class="form-control" id="sin_fi" min="<?= $hace90 ?>" max="<?= $hoy ?>">
                    </div>
                    <div class="form-group col-md-4">
                      <label>Fecha fin *</label>
                      <input type="date" class="form-control" id="sin_ff" min="<?= $hace90 ?>" max="<?= $hoy ?>">
                    </div>
                  </div>
                  <div class="form-row">
                    <div class="form-group col-md-6">
                      <label>Lugar</label>
                      <input type="text" class="form-control" id="sin_lugar" placeholder="Ciudad / Planta / Cliente">
                    </div>
                    <div class="form-group col-md-6">
                      <label>Cliente</label>
                      <input type="text" class="form-control" id="sin_cliente" placeholder="Cliente(s)">
                    </div>
                  </div>

                  <hr class="my-3">
                  <h6 class="mb-3">2) Captura tus comprobantes</h6>

                  <div id="sin_gastosWrap" class="mb-2"></div>
                  <button type="button" id="sin_btnAddGasto" class="btn btn-outline-primary btn-sm">
                    <i class="feather icon-plus-circle"></i> Agregar gasto
                  </button>
                  <div class="upload-hint mt-2">PDF o imágenes con OCR automático.</div>

                  <hr class="my-3">

                  <div class="form-group">
                    <label>Notas/Comentarios</label>
                    <textarea id="sin_notas" class="form-control" rows="2" placeholder="Detalles relevantes para Finanzas..."></textarea>
                  </div>
                </div>
              </div>

              <div class="card card-soft">
                <div class="card-body d-flex justify-content-between">
                  <button type="button" class="btn btn-light" id="btnLimpiarSin">
                    <i class="feather icon-rotate-ccw"></i> Limpiar
                  </button>
                  <button type="button" class="btn btn-primary" id="btnGuardarSin">
                    <i class="feather icon-save"></i> Guardar comprobación
                  </button>
                </div>
              </div>
            </div>

            <div class="col-lg-4">
              <div class="card card-soft sticky-summary">
                <div class="card-body">
                  <h6 class="mb-3">Resumen</h6>
                  <div class="kv"><span class="subtle">Comprobado</span><span id="sin_resComp">$0.00 MXN</span></div>
                  <div class="kv"><span class="subtle">Empresa</span><span id="sin_resEmp">—</span></div>
                  <div class="kv"><span class="subtle">Rango</span><span id="sin_resRan">—</span></div>
                  <div class="kv"><span class="subtle">Lugar</span><span id="sin_resLug">—</span></div>
                  <div class="kv"><span class="subtle">Cliente</span><span id="sin_resCli">—</span></div>
                </div>
              </div>
            </div>
          </div>
        </div> <!-- /SIN ANTICIPO -->
      </div> <!-- /tab-content -->

    </div>
  </div>

  <script>const USER_ID = <?= (int)$idUsuario ?>;</script>

  <!-- JS base -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

  <!-- OCR & helpers -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.14.305/pdf.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/tesseract.js@2/dist/tesseract.min.js"></script>

<script>
  // ======= PDF.js worker (necesario para leer PDFs con pdf.js) =======
  if (window.pdfjsLib) {
    pdfjsLib.GlobalWorkerOptions.workerSrc =
      "https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.14.305/pdf.worker.min.js";
  }

  // ======= Utils =======
  const fmtMoney = n => (Number(n)||0).toLocaleString('es-MX',{style:'currency',currency:'MXN'});
  const parseMoney = v => {
    const s = (v||'').toString().replace(/[^0-9,.\-]/g,'').replace(/\s+/g,'');
    if (s.includes(',') && s.includes('.')) return parseFloat(s.replace(/,/g,'')) || 0;
    return parseFloat(s.replace(',','.')) || 0;
  };
  const to2 = n => (Number(n)||0).toFixed(2);

  // ======= Gasto card factory =======
  let gastoIdx = 0;
  function gastoCardHTML(prefix){
    const idx = ++gastoIdx;
    return `
      <div class="gasto-card" data-${prefix}-idx="${idx}">
        <div class="form-row">
          <div class="form-group col-md-4">
            <label>Tipo de gasto *</label>
            <select class="form-control" name="${prefix}_tipo_${idx}" required>
              <option value="">— Selecciona —</option>
              <?php foreach($tipos as $t){
                echo '<option value="'.(int)$t['id_tipo_gasto'].'">'.htmlspecialchars($t['tipo_gasto']).'</option>';
              } ?>
            </select>
          </div>
          <div class="form-group col-md-4">
            <label>Fecha *</label>
            <input type="date" class="form-control" name="${prefix}_fecha_${idx}" required>
          </div>
          <div class="form-group col-md-4">
            <label>Comprobante (PDF/imagen)</label>
            <input type="file" class="form-control-file ${prefix}-file" accept="application/pdf,image/*" name="${prefix}_file_${idx}">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group col-md-8">
            <label>Concepto / Descripción</label>
            <input type="text" class="form-control" name="${prefix}_concepto_${idx}" placeholder="Ej: Hotel, Taxi, Comidas...">
          </div>
          <div class="form-group col-md-4">
            <label>RFC (opcional)</label>
            <input
              type="text"
              class="form-control"
              name="${prefix}_rfc_${idx}"
              maxlength="13"
              placeholder="RFC del emisor"
              oninput="this.value=this.value.toUpperCase()"
              pattern="[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}"
              title="RFC 12/13 caracteres (p.ej. ABCD001231XYZ)">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group col-md-3">
            <label>Subtotal</label>
            <input type="number" min="0" step="0.01" class="form-control ${prefix}-subtotal" name="${prefix}_subtotal_${idx}" placeholder="0.00">
          </div>
          <div class="form-group col-md-3">
            <label>IVA</label>
            <input type="number" min="0" step="0.01" class="form-control ${prefix}-iva" name="${prefix}_iva_${idx}" placeholder="0.00">
          </div>
          <div class="form-group col-md-3">
            <label>Total *</label>
            <input type="number" min="0" step="0.01" class="form-control ${prefix}-total" name="${prefix}_total_${idx}" placeholder="0.00" disabled>
          </div>
          <div class="form-group col-md-3 d-flex align-items-end gasto-actions">
            <button type="button" class="btn btn-light btn-sm ${prefix}-recalc"><i class="feather icon-rotate-ccw"></i> Calcular</button>
            <button type="button" class="btn btn-outline-danger btn-sm ${prefix}-remove"><i class="feather icon-trash-2"></i> Quitar</button>
          </div>
        </div>
      </div>
    `;
  }

  // ======= Con Anticipo =======
  const $selAnt   = document.getElementById('sel_anticipo');
  const $wrapCon  = document.getElementById('gastosWrap');
  const $resAnt   = document.getElementById('resAnt');
  const $resComp  = document.getElementById('resComp');
  const $resDiff  = document.getElementById('resDiff');
  const $resEmp   = document.getElementById('resEmp');
  const $resRan   = document.getElementById('resRan');
  const $resLug   = document.getElementById('resLug');
  const $resCli   = document.getElementById('resCli');

  function recalcCon(){
    let suma = 0;
    $wrapCon.querySelectorAll('input.con-total, input[class*="con-total"]').forEach(i=> suma += parseMoney(i.value));
    $resComp.textContent = fmtMoney(suma);

    const anticipo = parseMoney($selAnt.selectedOptions[0]?.dataset.monto || 0);
    $resAnt.textContent = fmtMoney(anticipo);

    const diff = suma - anticipo;
    let txt = '—';
    let cls = 'badge badge-secondary';
    if(diff === 0){ txt = 'Saldo $0.00'; }
    else if(diff > 0){ txt = `Reposición ${fmtMoney(diff)}`; cls = 'badge badge-success'; }
    else { txt = `Devolver ${fmtMoney(Math.abs(diff))}`; cls = 'badge badge-danger'; }
    $resDiff.textContent = txt;
    $resDiff.className = cls;
  }

  function bindConEvents(scope){
    scope.querySelectorAll('.con-recalc').forEach(btn=>{
      btn.addEventListener('click', ()=>{
        const card = btn.closest('.gasto-card');
        const sub = parseMoney(card.querySelector('.con-subtotal').value);
        const iva = parseMoney(card.querySelector('.con-iva').value);
        card.querySelector('.con-total').value = to2(sub + iva);
        recalcCon();
      });
    });
    scope.querySelectorAll('.con-total, .con-subtotal, .con-iva').forEach(inp=>{
      inp.addEventListener('input', recalcCon);
    });
    scope.querySelectorAll('.con-remove').forEach(btn=>{
      btn.addEventListener('click', ()=>{ btn.closest('.gasto-card').remove(); recalcCon(); });
    });
    // OCR
    scope.querySelectorAll('.con-file').forEach(inp=>{
      inp.addEventListener('change', ()=> handleOCR(inp, 'con'));
    });
  }

  document.getElementById('btnAddGasto').addEventListener('click', ()=>{
    const tmp = document.createElement('div');
    tmp.innerHTML = gastoCardHTML('con');
    const node = tmp.firstElementChild;
    $wrapCon.appendChild(node);
    // añade las clases que usa recalcCon para encontrarlos (por si el HTML vino sin ellas)
    node.querySelector(`input[name^="con_total_"]`)?.classList.add('con-total');
    node.querySelector(`input[name^="con_subtotal_"]`)?.classList.add('con-subtotal');
    node.querySelector(`input[name^="con_iva_"]`)?.classList.add('con-iva');
    bindConEvents(node);
  });

  $selAnt.addEventListener('change', ()=>{
    const opt = $selAnt.selectedOptions[0];
    if(!opt || !opt.value){
      $resEmp.textContent='—'; $resRan.textContent='—'; $resLug.textContent='—'; $resCli.textContent='—';
      $resAnt.textContent=fmtMoney(0); recalcCon(); return;
    }
    $resEmp.textContent = opt.dataset.empresa || '—';
    $resRan.textContent = opt.dataset.rango   || '—';
    $resLug.textContent = opt.dataset.lugar   || '—';
    $resCli.textContent = opt.dataset.cliente || '—';
    recalcCon();
  });

  // ======= Candados anti doble envío =======
  let _guardandoCon = false;
  let _guardandoSin = false;

  // Enlazar handlers solo una vez aunque el script se cargue 2 veces
  if (!window.__bindGuardarCon__) {
    window.__bindGuardarCon__ = true;
    document.getElementById('btnGuardarCon').addEventListener('click', guardarCon);
  }
  if (!window.__bindGuardarSin__) {
    window.__bindGuardarSin__ = true;
    document.getElementById('btnGuardarSin').addEventListener('click', guardarSin);
  }

  async function guardarCon(){
    const btn = document.getElementById('btnGuardarCon');
    if (_guardandoCon) return;
    _guardandoCon = true;

    if(!$selAnt.value) { _guardandoCon=false; return Swal.fire('Selecciona un anticipo','','warning'); }
    if(!$wrapCon.querySelector('.gasto-card')){ _guardandoCon=false; return Swal.fire('Agrega al menos un gasto','','warning'); }

    // Construir FormData
    const fd = new FormData();
    fd.append('modo','con');
    fd.append('anticipo', $selAnt.value);
    fd.append('notas', document.getElementById('notas_con').value||'');

    const cards = $wrapCon.querySelectorAll('.gasto-card');
    let idx=0;
    for (const card of cards){
      const tipo = card.querySelector('select[name^="con_tipo_"]').value;
      const fecha= card.querySelector('input[name^="con_fecha_"]').value;
      const conc = card.querySelector('input[name^="con_concepto_"]').value;
      const rfc  = card.querySelector('input[name^="con_rfc_"]').value;
      const sub  = card.querySelector('input[name^="con_subtotal_"]').value;
      const iva  = card.querySelector('input[name^="con_iva_"]').value;
      const tot  = card.querySelector('input[name^="con_total_"]').value;
      const file = card.querySelector('input[name^="con_file_"]').files[0] || null;

      if(!tipo || !fecha || !tot){
        _guardandoCon=false;
        return Swal.fire('Verifica tus gastos','Tipo, fecha y total son obligatorios','warning');
      }
      fd.append(`gastos[${idx}][tipo]`, tipo);
      fd.append(`gastos[${idx}][fecha]`, fecha);
      fd.append(`gastos[${idx}][concepto]`, conc);
      fd.append(`gastos[${idx}][rfc]`, rfc);
      fd.append(`gastos[${idx}][subtotal]`, sub);
      fd.append(`gastos[${idx}][iva]`, iva);
      fd.append(`gastos[${idx}][total]`, tot);
      if(file) fd.append(`gastos[${idx}][file]`, file);
      idx++;
    }

    // UI “Guardando…”
    const originalHTML = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Guardando...';
    Swal.fire({title:'Guardando comprobación', html:'Enviando datos…', allowOutsideClick:false, didOpen:()=>Swal.showLoading()});

    try{
      const r = await fetch('php/comprobacion_save.php', { method:'POST', body:fd });
      const js = await r.json();
      Swal.close();
      if(js.ok){
        await Swal.fire('Comprobación guardada','Tu información fue enviada a Finanzas','success');
        location.reload();
      }else{
        await Swal.fire('Error', js.msg || 'No fue posible guardar','error');
      }
    }catch(err){
      Swal.close();
      await Swal.fire('Error','Fallo de red','error');
    }finally{
      btn.disabled = false;
      btn.innerHTML = originalHTML;
      _guardandoCon = false;
    }
  }

  // ======= Sin Anticipo =======
  const $wrapSin  = document.getElementById('sin_gastosWrap');
  const $sinEmp   = document.getElementById('sin_empresa');
  const $sinFi    = document.getElementById('sin_fi');
  const $sinFf    = document.getElementById('sin_ff');
  const $sinRan   = document.getElementById('sin_resRan');
  const $sinEmpV  = document.getElementById('sin_resEmp');
  const $sinLugV  = document.getElementById('sin_resLug');
  const $sinCliV  = document.getElementById('sin_resCli');
  const $sinCompV = document.getElementById('sin_resComp');

  function recalcSin(){
    let suma = 0;
    $wrapSin.querySelectorAll('input.sin-total, input[class*="sin-total"]').forEach(i=> suma += parseMoney(i.value));
    $sinCompV.textContent = fmtMoney(suma);
  }
  function updateSinSummary(){
    const empName = $sinEmp.options[$sinEmp.selectedIndex]?.text || '—';
    $sinEmpV.textContent = empName;
    const fi = $sinFi.value ? new Date($sinFi.value) : null;
    const ff = $sinFf.value ? new Date($sinFf.value) : null;
    const fmt = d => d ? d.toLocaleDateString('es-MX') : '—';
    $sinRan.textContent = (fi||ff) ? `${fmt(fi)} - ${fmt(ff)}` : '—';
    $sinLugV.textContent = document.getElementById('sin_lugar').value || '—';
    $sinCliV.textContent = document.getElementById('sin_cliente').value || '—';
  }

  function bindSinEvents(scope){
    scope.querySelectorAll('.sin-recalc').forEach(btn=>{
      btn.addEventListener('click', ()=>{
        const card = btn.closest('.gasto-card');
        const sub = parseMoney(card.querySelector('.sin-subtotal').value);
        const iva = parseMoney(card.querySelector('.sin-iva').value);
        card.querySelector('.sin-total').value = to2(sub + iva);
        recalcSin();
      });
    });
    scope.querySelectorAll('.sin-total, .sin-subtotal, .sin-iva').forEach(inp=>{
      inp.addEventListener('input', recalcSin);
    });
    scope.querySelectorAll('.sin-remove').forEach(btn=>{
      btn.addEventListener('click', ()=>{ btn.closest('.gasto-card').remove(); recalcSin(); });
    });
    scope.querySelectorAll('.sin-file').forEach(inp=>{
      inp.addEventListener('change', ()=> handleOCR(inp, 'sin'));
    });
  }

  document.getElementById('sin_btnAddGasto').addEventListener('click', ()=>{
    const tmp = document.createElement('div');
    tmp.innerHTML = gastoCardHTML('sin');
    const node = tmp.firstElementChild;
    $wrapSin.appendChild(node);
    node.querySelector(`input[name^="sin_total_"]`)?.classList.add('sin-total');
    node.querySelector(`input[name^="sin_subtotal_"]`)?.classList.add('sin-subtotal');
    node.querySelector(`input[name^="sin_iva_"]`)?.classList.add('sin-iva');
    bindSinEvents(node);
  });

  [$sinEmp,$sinFi,$sinFf,document.getElementById('sin_lugar'),document.getElementById('sin_cliente')].forEach(el=>{
    el.addEventListener('input', updateSinSummary);
    el.addEventListener('change', updateSinSummary);
  });

  async function guardarSin(){
  const btn = document.getElementById('btnGuardarSin');
  if (_guardandoSin) return;
  _guardandoSin = true;

  if(!$sinEmp.value){
    _guardandoSin = false;
    return Swal.fire('Selecciona la empresa','','warning');
  }
  if(!$sinFi.value || !$sinFf.value){
    _guardandoSin = false;
    return Swal.fire('Falta rango de fechas','','warning');
  }
  if($sinFf.value < $sinFi.value){
    _guardandoSin = false;
    return Swal.fire('Rango inválido','Fin no puede ser menor que inicio','warning');
  }
  if(!$wrapSin.querySelector('.gasto-card')){
    _guardandoSin = false;
    return Swal.fire('Agrega al menos un gasto','','warning');
  }

  const fd = new FormData();
  fd.append('modo','sin');
  fd.append('estado_final','5');
  fd.append('empresa',$sinEmp.value);
  fd.append('fi',$sinFi.value);
  fd.append('ff',$sinFf.value);
  fd.append('lugar', document.getElementById('sin_lugar').value || '');
  fd.append('cliente', document.getElementById('sin_cliente').value || '');
  fd.append('notas', document.getElementById('sin_notas').value || '');

  const cards = $wrapSin.querySelectorAll('.gasto-card');
  let idx = 0;
  for (const card of cards){
    const tipo = card.querySelector('select[name^="sin_tipo_"]').value;
    const fecha = card.querySelector('input[name^="sin_fecha_"]').value;
    const conc  = card.querySelector('input[name^="sin_concepto_"]').value;
    const rfc   = card.querySelector('input[name^="sin_rfc_"]').value;
    const sub   = card.querySelector('input[name^="sin_subtotal_"]').value;
    const iva   = card.querySelector('input[name^="sin_iva_"]').value;
    const tot   = card.querySelector('input[name^="sin_total_"]').value;
    const file  = card.querySelector('input[name^="sin_file_"]').files[0] || null;

    if(!tipo || !fecha || !tot){
      _guardandoSin = false;
      return Swal.fire(
        'Verifica tus gastos',
        'Tipo, fecha y total son obligatorios',
        'warning'
      );
    }

    fd.append(`gastos[${idx}][tipo]`, tipo);
    fd.append(`gastos[${idx}][fecha]`, fecha);
    fd.append(`gastos[${idx}][concepto]`, conc);
    fd.append(`gastos[${idx}][rfc]`, rfc);
    fd.append(`gastos[${idx}][subtotal]`, sub);
    fd.append(`gastos[${idx}][iva]`, iva);
    fd.append(`gastos[${idx}][total]`, tot);
    if(file) fd.append(`gastos[${idx}][file]`, file);
    idx++;
  }

  const originalHTML = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Guardando...';
  Swal.fire({
    title:'Guardando comprobación',
    html:'Enviando datos…',
    allowOutsideClick:false,
    didOpen:()=>Swal.showLoading()
  });

  try{
    const r = await fetch('php/comprobacion_save.php', { method:'POST', body:fd });
    const js = await r.json();
    Swal.close();

    if(js.ok){
      await Swal.fire(
        'Comprobación guardada',
        'Se envió a tu jefe para aprobación.',
        'success'
      );
      location.reload();
    }else{
      await Swal.fire('Error', js.msg || 'No fue posible guardar','error');
    }
  }catch(err){
    Swal.close();
    await Swal.fire('Error','Fallo de red','error');
  }finally{
    btn.disabled = false;
    btn.innerHTML = originalHTML;
    _guardandoSin = false;
  }
}

  document.getElementById('btnLimpiarSin').addEventListener('click', ()=>{
    $sinEmp.value=''; $sinFi.value=''; $sinFf.value='';
    document.getElementById('sin_lugar').value='';
    document.getElementById('sin_cliente').value='';
    document.getElementById('sin_notas').value='';
    $wrapSin.innerHTML='';
    $sinEmpV.textContent='—'; $sinRan.textContent='—'; $sinLugV.textContent='—'; $sinCliV.textContent='—';
    $sinCompV.textContent=fmtMoney(0);
  });

  // ======= OCR UX helpers =======
  let __reviewNoticeShown = false;

  function showReviewNoticeOnce(){
    if(__reviewNoticeShown) return;
    const n = document.getElementById('reviewNotice');
    if(n){ n.style.display = 'flex'; }
    __reviewNoticeShown = true;
  }

  function createOcrOverlay(card){
    let ov = card.querySelector('.ocr-overlay');
    if(ov) return ov;
    card.classList.add('is-ocring');
    card.setAttribute('aria-busy','true');
    ov = document.createElement('div');
    ov.className = 'ocr-overlay';
    ov.innerHTML = `
      <div class="ocr-spinner" aria-hidden="true"></div>
      <div class="h6 mb-1" style="font-weight:700;">Analizando comprobante...</div>
      <div class="small" style="color:#334155;">Estamos leyendo tu archivo. Puedes seguir capturando otros campos.</div>
      <div class="ocr-progress" aria-label="Progreso de OCR"><div class="ocr-bar"></div></div>
    `;
    card.appendChild(ov);
    return ov;
  }

  function updateOcrProgress(card, p){
    const bar = card.querySelector('.ocr-bar');
    if(bar){ bar.style.width = Math.max(0, Math.min(100, Math.round(p*100))) + '%'; }
  }

  function removeOcrOverlay(card){
    const ov = card.querySelector('.ocr-overlay');
    if(ov){ ov.remove(); }
    card.classList.remove('is-ocring');
    card.removeAttribute('aria-busy');
  }

  // ======= OCR (PDF / Imagen) =======
  async function handleOCR(input, prefix){
    const file = input.files?.[0];
    if(!file) return;
    const card = input.closest('.gasto-card');

    const overlay = createOcrOverlay(card);
    updateOcrProgress(card, 0);

    const fill = (obj)=>{
      const set = (sel,val)=>{ if(val){ const el = card.querySelector(sel); if(el && !el.value) el.value = val; } };
      set(`input[name^="${prefix}_concepto_"]`, obj.concepto);
      set(`input[name^="${prefix}_subtotal_"]`, obj.subtotal);
      set(`input[name^="${prefix}_iva_"]`,      obj.iva);
      set(`input[name^="${prefix}_total_"]`,    obj.total);
      set(`input[name^="${prefix}_rfc_"]`,      obj.rfc);
      if(obj.fecha){
        const m = obj.fecha.match(/(\d{2})[\/\-](\d{2})[\/\-](\d{4})/);
        if(m){
          const iso = `${m[3]}-${m[2]}-${m[1]}`;
          const fEl = card.querySelector(`input[name^="${prefix}_fecha_"]`);
          if(fEl && !fEl.value) fEl.value = iso;
        }
      }
      if(prefix==='con') recalcCon(); else recalcSin();
    };

    try{
      const logger = m => {
        if(m && typeof m.progress === 'number'){
          updateOcrProgress(card, m.progress);
        }
      };

      if(typeof pdfjsLib === 'undefined' || typeof Tesseract === 'undefined'){
        throw new Error('Librerías OCR no cargadas');
      }

      let text = '';
      if(file.type === 'application/pdf'){
        const arr = new Uint8Array(await file.arrayBuffer());
        const pdf = await pdfjsLib.getDocument({data: arr}).promise;
        const page = await pdf.getPage(1);
        const vp   = page.getViewport({scale: 2});
        const cnv  = document.createElement('canvas');
        cnv.width  = vp.width; cnv.height = vp.height;
        await page.render({canvasContext: cnv.getContext('2d'), viewport: vp}).promise;
        // Idiomas mejorados (como “venía haciendo”)
        const res = await Tesseract.recognize(cnv, 'spa+eng', { logger });
        text = res?.data?.text || '';
      } else if (file.type.startsWith('image/')){
        const res = await Tesseract.recognize(file, 'spa+eng', { logger });
        text = res?.data?.text || '';
      } else {
        removeOcrOverlay(card);
        return;
      }

      // Parsers básicos
      const fecha    = (text.match(/(\d{2}[\/\-]\d{2}[\/\-]\d{4})/)||[])[1] || '';
      const total    = (text.match(/Total\s*[:\-]?\s*\$?\s*([\d.,]+)/i)||[])[1] || '';
      const subtotal = (text.match(/Subtotal\s*[:\-]?\s*\$?\s*([\d.,]+)/i)||[])[1] || '';
      const iva      = (text.match(/\bIVA\b\s*[:\-]?\s*\$?\s*([\d.,]+)/i)||[])[1] || '';
      const lines    = text.split(/\n+/).map(s=>s.trim()).filter(Boolean);
      const concepto = (lines[0] || '').slice(0,90);

      // RFC detectado
      const rfcMatchArr = (text || '').toUpperCase().match(/\b[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}\b/);
      const rfcMatch = rfcMatchArr ? rfcMatchArr[0] : '';

      fill({fecha, concepto, subtotal, iva, total, rfc: rfcMatch});

      showReviewNoticeOnce();

      Swal.fire({
        toast:true, position:'top-end', icon:'info',
        title:'OCR completado',
        text:'Verifica y corrige si es necesario antes de guardar.',
        showConfirmButton:false, timer:3000
      });
    }catch(e){
      console.warn('OCR error', e);
      Swal.fire('No se pudo leer el archivo','Puedes capturar los campos de forma manual.','warning');
    }finally{
      removeOcrOverlay(card);
    }
  }
</script>



</body>
</html>
