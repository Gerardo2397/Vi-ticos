<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
session_start();
if (empty($_SESSION['active'])) { header('Location: ../index.php'); exit; }

$idJefe = (int)($_SESSION['id_usuario'] ?? 0);
$idUser = (int)($_GET['user'] ?? 0);
if ($idUser <= 0) { header('Location: colaboradores.php'); exit; }

require_once dirname(__DIR__) . '/conexion.php';

/* ---------- FOTO ---------- */
$avatarDefault = '/Connect/assets/images/avatar.png';
$avatarUrl     = $_SESSION['foto'] ?? null;

// polyfill por si tu PHP < 8
if (!function_exists('str_starts_with')) {
  function str_starts_with($haystack, $needle) { return substr($haystack,0,strlen($needle))===$needle; }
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
/* ---------- Validar jerarquía: que el user te reporte ---------- */
$sqlChk = "SELECT id_usuario, jefe_dir FROM usuarios WHERE id_usuario=? LIMIT 1";
$chk = $conexion->prepare($sqlChk); $chk->execute([$idUser]);
$urow = $chk->fetch(PDO::FETCH_ASSOC);
if (!$urow || (int)$urow['jefe_dir'] !== $idJefe) {
  header('HTTP/1.1 403 Forbidden'); echo "No autorizado."; exit;
}

/* ---------- Info del colaborador ---------- */
$avatarDefault = '/Connect/assets/images/avatar.png';
$sqlInfo = "
  SELECT 
    CONCAT(u.nombre,' ',u.apaterno) AS nombre,
    COALESCE(p.puesto, '') AS puesto,
    CASE
      WHEN u.foto IS NULL OR u.foto='' THEN :avatar
      WHEN u.foto REGEXP '^(https?://|/)' THEN u.foto
      ELSE CONCAT('/Connect/uploads/', u.foto)
    END AS foto
  FROM usuarios u
  LEFT JOIN rol p ON p.id_rol = u.id_rol
  WHERE u.id_usuario = :uid
  LIMIT 1
";
$stInfo = $conexion->prepare($sqlInfo);
$stInfo->execute([':uid'=>$idUser, ':avatar'=>$avatarDefault]);
$inf = $stInfo->fetch(PDO::FETCH_ASSOC);
$nombreCol = $inf['nombre'] ?? 'Colaborador';
$puestoArea= $inf['puesto'] ?: ($inf['area'] ?: 'Colaborador');
$fotoCol   = $inf['foto'] ?? $avatarDefault;

/* ---------- KPIs rápidos (counts por estado) ---------- */
$sqlKPI = "
  SELECT
    SUM(CASE WHEN r.id_estado_anticipo = 1 THEN 1 ELSE 0 END) AS aprobados,
    SUM(CASE WHEN r.id_estado_anticipo = 2 THEN 1 ELSE 0 END) AS en_revision,
    SUM(CASE WHEN r.id_estado_anticipo = 3 THEN 1 ELSE 0 END) AS rechazados,
    SUM(CASE WHEN r.id_estado_anticipo = 4 THEN 1 ELSE 0 END) AS comprobados,
    COUNT(*) AS total_reportes,
    MAX(r.fecha_creacion) AS ultima_sol
  FROM reporte r
  WHERE r.id_usuario = :uid
";
$stK = $conexion->prepare($sqlKPI);
$stK->execute([':uid'=>$idUser]);
$kpi = $stK->fetch(PDO::FETCH_ASSOC);
$ultima = $kpi['ultima_sol'] ? date('d/M/Y H:i', strtotime($kpi['ultima_sol'])) : '—';
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Solicitudes de <?= htmlspecialchars($nombreCol) ?></title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <meta name="description" content="Detalle de solicitudes de colaborador">
  <meta name="keywords" content="viaticos, reportes, colaborador">
  <meta name="author" content="Phoenixcoded" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">

  <!-- DataTables + Bootstrap 5 skin -->
  <link rel="stylesheet" href="https://cdn.datatables.net/2.0.1/css/dataTables.bootstrap5.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/responsive/3.0.0/css/responsive.bootstrap5.min.css">
  <link rel="stylesheet" href="https://cdn.datatables.net/buttons/3.0.0/css/buttons.bootstrap5.min.css">
  <!-- Daterangepicker -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.css"/>

  <style>
    .card-soft {border:0; border-radius:1rem; box-shadow:0 10px 28px rgba(0,0,0,.07);}
    .avatar-lg{width:72px;height:72px;border-radius:50%;object-fit:cover;border:2px solid #f0f2f5}
    .subtle{color:#6c757d}
    .kpi-box{border-radius:.8rem; background:#f7f9fb; padding:.9rem 1rem;}
    .kpi-big{font-size:1.4rem; font-weight:700;}
    .dataTables_wrapper .dataTables_paginate .pagination { gap:.25rem; }
    .dataTables_wrapper .page-link { border-radius:.6rem; }
    table.dataTable thead th { text-transform: uppercase; font-size:.78rem; letter-spacing:.02em; }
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
                <h5 class="m-b-10">Sistema de Viáticos</h5>
              </div>
              <ul class="breadcrumb">
                <li class="breadcrumb-item"><a href="colaboradores.php"><i class="feather icon-arrow-left"></i> Volver</a></li>
                <li class="breadcrumb-item">Viáticos</li>
                <li class="breadcrumb-item"><a href="#!">Solicitudes de <?= htmlspecialchars($nombreCol) ?></a></li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      <!-- Header del colaborador -->
      <div class="card card-soft mb-3">
        <div class="card-body">
          <div class="d-flex align-items-center flex-wrap">
            <img class="avatar-lg mr-3 mb-3 mb-md-0" src="<?= htmlspecialchars($fotoCol) ?>" alt="avatar">
            <div class="mr-auto">
              <div class="h5 mb-1"><?= htmlspecialchars($nombreCol) ?></div>
              <div class="small subtle"><?= htmlspecialchars($puestoArea) ?></div>
              <div class="small subtle">Última solicitud: <strong><?= $ultima ?></strong></div>
            </div>
            <div class="d-flex flex-wrap" style="gap:.75rem">
              <div class="kpi-box text-center">
                <div class="subtle small">Total</div>
                <div class="kpi-big"><?= (int)($kpi['total_reportes'] ?? 0) ?></div>
              </div>
              <div class="kpi-box text-center">
                <div class="subtle small">Aprobados</div>
                <div class="kpi-big text-success"><?= (int)($kpi['aprobados'] ?? 0) ?></div>
              </div>
              <div class="kpi-box text-center">
                <div class="subtle small">En revisión</div>
                <div class="kpi-big text-info"><?= (int)($kpi['en_revision'] ?? 0) ?></div>
              </div>
              <div class="kpi-box text-center">
                <div class="subtle small">Rechazados</div>
                <div class="kpi-big text-danger"><?= (int)($kpi['rechazados'] ?? 0) ?></div>
              </div>
              <div class="kpi-box text-center">
                <div class="subtle small">Comprobados</div>
                <div class="kpi-big text-secondary"><?= (int)($kpi['comprobados'] ?? 0) ?></div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Filtros -->
      <div class="card card-soft mb-3">
        <div class="card-body">
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <div class="form-group m-0 mr-2">
              <label class="mb-0 small subtle">Rango:</label>
              <div class="input-group">
                <input type="text" id="filtro_rango" class="form-control" placeholder="Selecciona rango">
                <div class="input-group-append">
                  <button id="btn_limpiar_filtro" class="btn btn-light" type="button" title="Limpiar"><i class="feather icon-x"></i></button>
                </div>
              </div>
            </div>
            <div class="form-group m-0 mr-2">
              <label class="mb-0 small subtle">Estado:</label>
              <select id="filtro_estado" class="form-control">
                <option value="">Todos</option>
                <option value="1">Aprobado</option>
                <option value="2">En revisión</option>
                <option value="3">Rechazado</option>
                <option value="4">Comprobado</option>
              </select>
            </div>
          </div>
        </div>
      </div>

      <!-- Tabla -->
      <div class="card card-soft">
        <div class="card-body">
          <table id="tblUser" class="table table-striped table-hover align-middle nowrap" style="width:100%">
            <thead>
              <tr>
                <th>Folio</th>
                <th>Empresa</th>
                <th>Inicio</th>
                <th>Fin</th>
                <th>Lugar</th>
                <th>Cliente</th>
                <th>Monto</th>
                <th>Estado</th>
                <th>Creado</th>
                <th>Acciones</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
          <small class="text-muted d-block mt-2">
            <i class="feather icon-info"></i> Exporta a Excel o PDF desde los botones superiores.
          </small>
        </div>
      </div>

    </div>
  </div>

  <script>const USER_ID = <?= (int)$idUser ?>;</script>

  <!-- JS base -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>

  <!-- Libs -->
  <script src="https://cdn.jsdelivr.net/npm/moment@2.30.1/moment.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/moment@2.30.1/locale/es.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.min.js"></script>

  <script src="https://cdn.datatables.net/2.0.1/js/dataTables.min.js"></script>
  <script src="https://cdn.datatables.net/2.0.1/js/dataTables.bootstrap5.min.js"></script>
  <script src="https://cdn.datatables.net/responsive/3.0.0/js/dataTables.responsive.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/3.0.0/js/dataTables.buttons.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/3.0.0/js/buttons.bootstrap5.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/3.0.0/js/buttons.html5.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/3.0.0/js/buttons.print.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>

  <script>
    function money(n){ return (Number(n)||0).toLocaleString('es-MX',{style:'currency',currency:'MXN'}); }
    function badgeEstadoId(id){
      const mapTxt = {1:'Aprobado',2:'En revisión',3:'Rechazado',4:'Comprobado'};
      const mapCls = {1:'success', 2:'info',      3:'danger',   4:'secondary'};
      const t = mapTxt[id] || ('Estado '+id);
      const c = mapCls[id] || 'light';
      return `<span class="badge badge-${c}">${t}</span>`;
    }

    let tblUser;
    $(function(){
      // Rango
      moment.locale('es');
      const $r = $('#filtro_rango');
      $r.daterangepicker({
        autoUpdateInput:false,
        locale:{ cancelLabel:'Limpiar', applyLabel:'Aplicar', format:'YYYY-MM-DD' },
        opens:'left'
      });
      $r.on('apply.daterangepicker', function(ev, picker){
        $(this).val(picker.startDate.format('YYYY-MM-DD')+' - '+picker.endDate.format('YYYY-MM-DD'));
        tblUser.draw();
      });
      $r.on('cancel.daterangepicker', function(){ $(this).val(''); tblUser.draw(); });
      $('#btn_limpiar_filtro').on('click', function(){ $r.val(''); $('#filtro_estado').val(''); tblUser.draw(); });
      $('#filtro_estado').on('change', ()=> tblUser.draw());

      // DataTable
      tblUser = $('#tblUser').DataTable({
        responsive: { details: { type: 'inline' } },
        processing: true,
        serverSide: true,
        ajax:{
          url:'php/anticipos_list_team.php',
          type:'POST',
          data: function(d){
            d.user  = USER_ID;
            d.rango = $('#filtro_rango').val();
            d.estado= $('#filtro_estado').val();
          }
        },
        columns:[
          {data:'folio', width:'70px'},
          {data:'empresa'},
          {data:'inicio', render:d=> moment(d).format('YYYY-MM-DD')},
          {data:'fin',    render:d=> moment(d).format('YYYY-MM-DD')},
          {data:'lugar'},
          {data:'cliente'},
          {data:'monto',  render:d=> money(d)},
          {data:'estado', render:id=> badgeEstadoId(id), orderable:false},
          {data:'creado', render:d=> moment(d).fromNow()},
          {data:null, orderable:false, searchable:false, width:'110px', render:(row)=> `
            <div class="btn-group btn-group-sm">
              <a class="btn btn-outline-secondary" href="anticipo_detalle.php?id=${row.folio}" title="Ver"><i class="feather icon-eye"></i></a>
            </div>`
          }
        ],
        order: [[0,'desc']],
        dom: "<'row mb-3'<'col-sm-12 col-md-6'B><'col-sm-12 col-md-6'f>>" +
             "<'row'<'col-sm-12'tr>>" +
             "<'row mt-3'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
        buttons: [
          {extend:'excelHtml5', className:'btn btn-light', title:'Solicitudes de <?= addslashes($nombreCol) ?>'},
          {extend:'pdfHtml5',   className:'btn btn-light', title:'Solicitudes de <?= addslashes($nombreCol) ?>', orientation:'landscape', pageSize:'A4'},
          {extend:'print',      className:'btn btn-light', title:'Solicitudes de <?= addslashes($nombreCol) ?>'}
        ],
        pagingType: 'simple_numbers',
        pageLength: 10,
        lengthMenu: [[10,25,50,100], [10,25,50,100]],
        language:{ url:'https://cdn.datatables.net/plug-ins/1.13.7/i18n/es-MX.json' }
      });
    });
  </script>
</body>
</html>
