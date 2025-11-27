<?php
// anticipo.php
declare(strict_types=1);

session_start();
if (empty($_SESSION['active'])) {
  header('Location: ../index.php');
  exit;
}

$idUsuario = (int)($_SESSION['id_usuario'] ?? 0);
$idRol     = (int)($_SESSION['id_rol'] ?? 0);

require_once dirname(__DIR__) . '/conexion.php';
$conexion->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Fuerza UTF8 para evitar colaciones mixtas
$conexion->exec("SET NAMES utf8mb4");

function money_mx($n){ return '$'.number_format((float)$n, 2, '.', ',').' MXN'; }

/* ---------- FOTO ---------- */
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

/* ---------- Anticipos del usuario (1=Aprobado, 2=En revisión) ---------- */
$sqlAnt = "
  SELECT
    r.id_reporte,
    r.id_empresa,
    COALESCE(e.empresa,'') AS empresa,
    DATE_FORMAT(r.fecha_inicio,'%d/%m/%Y') AS fi,
    DATE_FORMAT(r.fecha_fin,  '%d/%m/%Y') AS ff,
    r.fecha_inicio AS fi_iso,
    r.fecha_fin    AS ff_iso,
    r.lugar,
    r.cliente,
    r.total,
    r.final,
    r.id_estado_anticipo,
    CASE 
      WHEN r.final IS NOT NULL AND r.final <> 0 THEN r.final
      ELSE CAST(REPLACE(REPLACE(REPLACE(r.total,' ',''),',','.'), '..','.') AS DECIMAL(12,2))
    END AS monto
  FROM reporte r
  LEFT JOIN empresa e ON e.id_empresa = r.id_empresa
  WHERE r.id_usuario = :uid
    AND r.id_estado_anticipo IN (1,2)
  ORDER BY r.id_reporte DESC
";
$stAnt = $conexion->prepare($sqlAnt);
$stAnt->execute([':uid'=>$idUsuario]);
$anticipos = $stAnt->fetchAll(PDO::FETCH_ASSOC);

/* ---------- Catálogo Empresa / Tipo de gasto (para “Nuevo anticipo”) ---------- */
$empresas = $conexion->query("SELECT id_empresa, empresa FROM empresa ORDER BY empresa")->fetchAll(PDO::FETCH_ASSOC);
$tipos    = $conexion->query("SELECT id_tipo_gasto, tipo_gasto FROM tipo_gasto ORDER BY tipo_gasto")->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Anticipos</title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <meta name="description" content="Anticipos de viáticos">
  <meta name="keywords" content="viaticos, anticipo, reporte">
  <meta name="author" content="Phoenixcoded" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">
  <style>
    .card-soft{border:0;border-radius:1rem;box-shadow:0 10px 28px rgba(0,0,0,.07);}
    .avatar-lg{width:72px;height:72px;border-radius:50%;object-fit:cover;border:2px solid #f0f2f5}
    .subtle{color:#6c757d}
    .kv{display:flex;justify-content:space-between;padding:.4rem 0;border-bottom:1px dashed #edf1f5}
    .kv:last-child{border-bottom:0}
    .table-clean th{font-weight:600;color:#6c757d;text-transform:uppercase;font-size:.78rem}
    .table-clean td{vertical-align:middle}
    .sticky-summary{position:sticky;top:1rem}
    .badge-soft{background:#f3f5f7;border:1px solid #e9ecef;color:#495057;border-radius:999px;padding:.2rem .6rem}
    .row-gut{row-gap: .75rem;}
    .gasto-row{display:flex; gap:.5rem; margin-bottom:.5rem;}
    .gasto-row select,.gasto-row input{flex:1}
    .gasto-row .w-wide{flex: 1.8}
    .gasto-row .w-narrow{flex: .8}
    .btn-pill{border-radius:999px}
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
                <h5 class="m-b-10">Anticipos</h5>
              </div>
              <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="index.php"><i class="feather icon-home"></i></a></li>
                <li class="breadcrumb-item">Viáticos</li>
                <li class="breadcrumb-item"><a href="#!">Anticipos</a></li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      <!-- Header usuario -->
      <div class="card card-soft mb-3">
        <div class="card-body d-flex align-items-center">
          <img class="avatar-lg mr-3" src="<?= htmlspecialchars($avatarUrl) ?>" alt="avatar">
          <div class="mr-auto">
            <div class="h6 mb-1">Hola, <?= htmlspecialchars($_SESSION['nombre'] ?? ''); ?></div>
            <div class="subtle">
              Revisa tus anticipos disponibles o genera uno nuevo.
            </div>
          </div>
          <a href="comprobacion.php" class="btn btn-primary btn-pill">
            <i class="feather icon-file-text"></i> Ir a Comprobación
          </a>
        </div>
      </div>

      <div class="row">
        <!-- Selector + resumen -->
        <div class="col-xl-5 col-lg-6">
          <div class="card card-soft">
            <div class="card-body">
              <h6 class="mb-3">Selecciona anticipo</h6>
              <div class="form-group">
                <label>Anticipo</label>
                <select id="sel_anticipo" class="form-control">
                  <option value="">— Elige folio —</option>
                  <?php foreach ($anticipos as $a):
                    $label = "#{$a['id_reporte']} · {$a['empresa']} · {$a['fi']}–{$a['ff']}";
                    $monto = number_format((float)$a['monto'], 2, '.', '');
                  ?>
                    <option
                      value="<?= (int)$a['id_reporte'] ?>"
                      data-monto="<?= htmlspecialchars($monto) ?>"
                      data-rango="<?= htmlspecialchars($a['fi'].' - '.$a['ff']) ?>"
                      data-lugar="<?= htmlspecialchars($a['lugar']) ?>"
                      data-cliente="<?= htmlspecialchars($a['cliente']) ?>"
                      data-empresa="<?= htmlspecialchars($a['empresa']) ?>"
                    >
                      <?= htmlspecialchars($label) ?> — <?= money_mx($a['monto']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <small class="subtle d-block mt-1">
                  Solo se muestran anticipos <strong>Aprobados</strong> o <strong>En revisión</strong>.
                </small>
              </div>

              <hr>

              <div class="sticky-summary">
                <h6 class="mb-3">Resumen</h6>
                <div class="kv"><span class="subtle">Empresa</span><span id="resEmp">—</span></div>
                <div class="kv"><span class="subtle">Rango</span><span id="resRan">—</span></div>
                <div class="kv"><span class="subtle">Lugar</span><span id="resLug">—</span></div>
                <div class="kv"><span class="subtle">Cliente</span><span id="resCli">—</span></div>
                <div class="kv"><span class="subtle">Monto</span><span id="resMon">$0.00 MXN</span></div>

                <div class="mt-3 d-flex">
                  <a id="goComprob" class="btn btn-outline-primary btn-pill mr-2 disabled" href="javascript:void(0)">
                    <i class="feather icon-check-circle"></i> Comprobar
                  </a>
                  <a id="goDetalle" class="btn btn-light btn-pill disabled" href="javascript:void(0)">
                    <i class="feather icon-external-link"></i> Ver detalle
                  </a>
                </div>
              </div>

            </div>
          </div>
        </div>

        <!-- Tabla de anticipos + NUEVO ANTICIPO -->
        <div class="col-xl-7 col-lg-6">
          <div class="card card-soft mb-3">
            <div class="card-body">
              <h6 class="mb-3">Anticipos disponibles</h6>
              <?php if (!$anticipos): ?>
                <div class="alert alert-light mb-0">
                  No tienes anticipos disponibles para comprobación.
                </div>
              <?php else: ?>
              <div class="table-responsive">
                <table class="table table-clean">
                  <thead>
                    <tr>
                      <th>Folio</th>
                      <th>Empresa</th>
                      <th>Rango</th>
                      <th>Lugar</th>
                      <th>Cliente</th>
                      <th class="text-right">Monto</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($anticipos as $a): ?>
                      <tr>
                        <td>#<?= (int)$a['id_reporte'] ?></td>
                        <td><?= htmlspecialchars($a['empresa']) ?></td>
                        <td><?= htmlspecialchars($a['fi'].' – '.$a['ff']) ?></td>
                        <td><?= htmlspecialchars($a['lugar'] ?: '—') ?></td>
                        <td><?= htmlspecialchars($a['cliente'] ?: '—') ?></td>
                        <td class="text-right"><?= money_mx($a['monto']) ?></td>
                        <td class="text-right">
                          <a class="btn btn-sm btn-outline-primary btn-pill"
                             href="comprobacion.php?anticipo=<?= (int)$a['id_reporte'] ?>">
                            Comprobar
                          </a>
                          <a class="btn btn-sm btn-light btn-pill"
                             href="anticipo_detalle.php?id=<?= (int)$a['id_reporte'] ?>">
                            Detalle
                          </a>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- ===================== NUEVO ANTICIPO ===================== -->
          <div class="card card-soft">
            <div class="card-body">
              <h6 class="mb-2">Nuevo anticipo</h6>
              <p class="subtle mb-3">Captura los datos del viaje y el desglose estimado por tipo de gasto.</p>

              <div class="row row-gut">
                <div class="col-md-4">
                  <label>Empresa *</label>
                  <select id="na_empresa" class="form-control">
                    <option value="">— Selecciona —</option>
                    <?php foreach ($empresas as $e): ?>
                      <option value="<?= (int)$e['id_empresa'] ?>"><?= htmlspecialchars($e['empresa']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-4">
                  <label>Fecha inicio *</label>
                  <input type="date" class="form-control" id="na_fi" min="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-4">
                  <label>Fecha fin *</label>
                  <input type="date" class="form-control" id="na_ff">
                </div>

                <div class="col-md-6">
                  <label>Lugar</label>
                  <input type="text" class="form-control" id="na_lugar" placeholder="Ciudad / Planta / Cliente">
                </div>
                <div class="col-md-6">
                  <label>Cliente</label>
                  <input type="text" class="form-control" id="na_cliente" placeholder="Cliente(s)">
                </div>
              </div>

              <hr>

              <h6 class="mb-2">Desglose por tipo de gasto</h6>
              <div id="na_gastosWrap"></div>
              <button type="button" id="na_btnAdd" class="btn btn-outline-primary btn-sm btn-pill">
                <i class="feather icon-plus-circle"></i> Agregar partida
              </button>

              <div class="mt-3">
                <div class="kv"><span class="subtle">Total estimado</span><span id="na_total">$0.00 MXN</span></div>
              </div>

              <hr>

              <div class="form-group">
                <label>Notas</label>
                <textarea id="na_notas" class="form-control" rows="2" placeholder="Comentarios al aprobador…"></textarea>
              </div>

              <div class="d-flex justify-content-between">
                <button id="na_btnClear" class="btn btn-light btn-pill" type="button">
                  <i class="feather icon-rotate-ccw"></i> Limpiar
                </button>
                <button id="na_btnSave" class="btn btn-primary btn-pill" type="button">
                  <i class="feather icon-save"></i> Guardar anticipo
                </button>
              </div>
            </div>
          </div>
          <!-- =================== /NUEVO ANTICIPO =================== -->
        </div>
      </div>

    </div>
  </div>

  <!-- JS base -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

  <script>
    // ===== Selector + Resumen (lado izquierdo) =====
    const $selAnt = document.getElementById('sel_anticipo');
    const $resEmp = document.getElementById('resEmp');
    const $resRan = document.getElementById('resRan');
    const $resLug = document.getElementById('resLug');
    const $resCli = document.getElementById('resCli');
    const $resMon = document.getElementById('resMon');
    const $goComp = document.getElementById('goComprob');
    const $goDet  = document.getElementById('goDetalle');

    const fmtMoney = n => (Number(n)||0).toLocaleString('es-MX',{style:'currency',currency:'MXN'});

    function updateSummary(){
      const opt = $selAnt.selectedOptions[0];
      if(!opt || !opt.value){
        $resEmp.textContent = '—';
        $resRan.textContent = '—';
        $resLug.textContent = '—';
        $resCli.textContent = '—';
        $resMon.textContent = fmtMoney(0)+' MXN';
        $goComp.classList.add('disabled');
        $goDet.classList.add('disabled');
        $goComp.href = 'javascript:void(0)';
        $goDet.href  = 'javascript:void(0)';
        return;
      }
      $resEmp.textContent = opt.dataset.empresa || '—';
      $resRan.textContent = opt.dataset.rango   || '—';
      $resLug.textContent = opt.dataset.lugar   || '—';
      $resCli.textContent = opt.dataset.cliente || '—';
      $resMon.textContent = fmtMoney(opt.dataset.monto || 0) + ' MXN';

      $goComp.classList.remove('disabled');
      $goDet.classList.remove('disabled');
      $goComp.href = 'comprobacion.php?anticipo=' + encodeURIComponent(opt.value);
      $goDet.href  = 'anticipo_detalle.php?id=' + encodeURIComponent(opt.value);
    }

    $selAnt.addEventListener('change', updateSummary);
    (function preloadFromQS(){
      const params = new URLSearchParams(location.search);
      const pre = params.get('anticipo');
      if(pre){
        const opt = [...$selAnt.options].find(o => o.value === pre);
        if(opt){ $selAnt.value = pre; }
      }
      updateSummary();
    })();

    // ===== Nuevo Anticipo =====
    const $naWrap   = document.getElementById('na_gastosWrap');
    const $naTotal  = document.getElementById('na_total');
    const $naAdd    = document.getElementById('na_btnAdd');
    const $naClear  = document.getElementById('na_btnClear');
    const $naSave   = document.getElementById('na_btnSave');

    const $naEmp = document.getElementById('na_empresa');
    const $naFi  = document.getElementById('na_fi');
    const $naFf  = document.getElementById('na_ff');
    const $naLug = document.getElementById('na_lugar');
    const $naCli = document.getElementById('na_cliente');
    const $naNot = document.getElementById('na_notas');

    let rowIdx = 0;
    function rowHTML(idx){
      return `
        <div class="gasto-row" data-row="${idx}">
          <select class="form-control w-wide na-tipo" required>
            <option value="">— Tipo de gasto —</option>
            <?php foreach ($tipos as $t): ?>
              <option value="<?= (int)$t['id_tipo_gasto'] ?>"><?= htmlspecialchars($t['tipo_gasto']) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="number" min="0" step="0.01" class="form-control w-narrow na-monto" placeholder="0.00" required>
          <button type="button" class="btn btn-outline-danger btn-sm btn-pill na-remove">
            <i class="feather icon-trash-2"></i>
          </button>
        </div>
      `;
    }

    function recalcTotal(){
      let s = 0;
      $naWrap.querySelectorAll('.na-monto').forEach(i => {
        s += parseFloat(i.value || '0') || 0;
      });
      $naTotal.textContent = fmtMoney(s) + ' MXN';
    }

    function addRow(){
      const idx = ++rowIdx;
      const tmp = document.createElement('div');
      tmp.innerHTML = rowHTML(idx);
      const node = tmp.firstElementChild;
      $naWrap.appendChild(node);

      node.querySelector('.na-monto').addEventListener('input', recalcTotal);
      node.querySelector('.na-remove').addEventListener('click', () => {
        node.remove(); recalcTotal();
      });
    }

    $naAdd.addEventListener('click', addRow);
    // inicia con una fila
    addRow();

    $naClear.addEventListener('click', ()=>{
      $naEmp.value = ''; $naFi.value = ''; $naFf.value = '';
      $naLug.value = ''; $naCli.value = ''; $naNot.value = '';
      $naWrap.innerHTML = ''; rowIdx = 0; addRow(); recalcTotal();
    });

    let isSavingNA = false;
    $naSave.addEventListener('click', async ()=>{
      if(isSavingNA) return;
      // Validaciones mínimas
      if(!$naEmp.value){ return Swal.fire('Selecciona la empresa','','warning'); }
      if(!$naFi.value  || !$naFf.value){ return Swal.fire('Falta rango de fechas','','warning'); }
      if($naFf.value < $naFi.value){ return Swal.fire('Rango inválido','Fin no puede ser menor que inicio','warning'); }
      if(!$naWrap.querySelector('.gasto-row')){ return Swal.fire('Agrega al menos una partida','','warning'); }
      const rows = [...$naWrap.querySelectorAll('.gasto-row')];
      for(const r of rows){
        const tipo = r.querySelector('.na-tipo').value;
        const mon  = r.querySelector('.na-monto').value;
        if(!tipo || !mon || parseFloat(mon)<=0){
          return Swal.fire('Verifica las partidas','Tipo y monto son obligatorios','warning');
        }
      }

      // Construir FormData
      const fd = new FormData();
fd.append('id_empresa', $naEmp.value);         // antes: 'empresa'
fd.append('fecha_inicio', $naFi.value);        // antes: 'fi'
fd.append('fecha_fin', $naFf.value);           // antes: 'ff'
fd.append('lugar', $naLug.value || '');
fd.append('cliente', $naCli.value || '');
fd.append('notas', $naNot.value || '');

// partidas: el PHP espera claves "monto_<id_tipo>"
let i = 0;
for (const r of [...$naWrap.querySelectorAll('.gasto-row')]) {
  const idTipo = r.querySelector('.na-tipo').value;
  const monto  = r.querySelector('.na-monto').value;
  // Enviar en el formato que parsea el backend actual
  fd.append(`monto_${idTipo}`, monto);

  // (opcional) si más adelante cambias el backend, puedes seguir enviando también la estructura:
  // fd.append(`tipos[${i}][id_tipo_gasto]`, idTipo);
  // fd.append(`tipos[${i}][monto]`, monto);
  i++;
}

      // UI guardando
      const original = $naSave.innerHTML;
      $naSave.disabled = true;
      isSavingNA = true;
      $naSave.innerHTML = '<span class="spinner-border spinner-border-sm mr-1" role="status" aria-hidden="true"></span> Guardando...';

      Swal.fire({
        title: 'Guardando anticipo',
        html: 'Estamos registrando tu solicitud…',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
      });

      try{
        // Cambia esta URL si tu endpoint se llama distinto
        const r = await fetch('php/anticipo_create.php', { method:'POST', body: fd });
        const isJSON = r.headers.get('content-type')?.includes('application/json');
        const js = isJSON ? await r.json() : { ok:false, msg:'Respuesta no válida del servidor' };

        Swal.close();

        if(js.ok){
          await Swal.fire('Anticipo creado', 'Tu solicitud fue registrada y enviada a revisión.', 'success');
          // Si responde con id, podemos redirigir a detalle
          if(js.id){ location.href = 'anticipo_detalle.php?id=' + encodeURIComponent(js.id); }
          else { location.reload(); }
        }else{
          await Swal.fire('Error', js.msg || 'No fue posible guardar', 'error');
        }
      }catch(err){
        Swal.close();
        await Swal.fire('Error','Fallo de red o servidor','error');
      }finally{
        $naSave.disabled = false;
        isSavingNA = false;
        $naSave.innerHTML = original;
      }
    });
  </script>
</body>
</html>
