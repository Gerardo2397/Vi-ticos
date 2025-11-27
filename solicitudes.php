<?php
session_start();
if (empty($_SESSION['active'])) {
  header('Location: ../index.php');
  exit;
}

$idUsuario = (int)($_SESSION['id_usuario'] ?? 0);
$idRol     = (int)($_SESSION['id_rol'] ?? 0);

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
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viaticos</title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <meta name="description" content="">
  <meta name="keywords" content="">
  <meta name="author" content="Phoenixcoded" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">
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
                <h5 class="m-b-10">Solicitudes de mis colaboradores</h5>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Contenido -->
      <div class="row g-3">
          <div class="col-12">
  <div class="card mt-2">
    <div class="card-body">
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <div class="form-group m-0 mr-2">
          <label class="mb-0 small text-muted">Rango:</label>
          <div class="input-group">
            <input type="text" id="filtro_rango" class="form-control" placeholder="Selecciona rango">
            <div class="input-group-append">
              <button id="btn_limpiar_filtro" class="btn btn-light" type="button" title="Limpiar"><i class="feather icon-x"></i></button>
            </div>
          </div>
        </div>
        <div class="form-group m-0 mr-2">
          <label class="mb-0 small text-muted">Estado:</label>
          <select id="filtro_estado" class="form-control">
            <option value="">Todos</option>
            <option value="1">Aprobado</option>
            <option value="2">En revisión</option>
            <option value="3">Rechazado</option>
            <option value="4">Comprobado</option>
          </select>
        </div>
        <div class="ml-auto text-muted small">
          Solo colaboradores que te reportan (jefe_dir = tu id)
        </div>
      </div>
    </div>
  </div>
</div>

<div class="col-12">
  <div class="card">
    <div class="card-body">
      <table id="tblTeam" class="table table-striped table-hover align-middle nowrap" style="width:100%">
        <thead>
          <tr>
            <th>Folio</th>
            <th>Colaborador</th>
            <th>Empresa</th>
            <th>Fecha viaje</th>
            <th>Fecha regreso</th>
            <th>Lugar</th>
            <th>Monto</th>
            <th>Estado</th>
            <th>Creado</th>
            <th>Acciones</th>
          </tr>
        </thead>
        <tbody></tbody>
      </table>
      <small class="text-muted d-block mt-2">
        <i class="feather icon-info"></i> Usa la búsqueda para filtrar por colaborador, cliente o lugar.
      </small>
    </div>
  </div>
</div>

</div>
 <!-- /row g-3 -->

    </div>
  </div>

  <!-- JS -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>
  <script>
function money(n){ return (Number(n)||0).toLocaleString('es-MX',{style:'currency',currency:'MXN'}); }
function badgeEstadoId(id){
  const mapTxt = {1:'Aprobado',2:'En revisión',3:'Rechazado',4:'Comprobado'};
  const mapCls = {1:'success', 2:'info',      3:'danger',   4:'secondary'};
  const t = mapTxt[id] || ('Estado '+id);
  const c = mapCls[id] || 'light';
  return `<span class="badge badge-${c}">${t}</span>`;
}

let tblTeam;

$(function(){
  // Filtro de rango
  moment.locale('es');
  const $r = $('#filtro_rango');
  $r.daterangepicker({
    autoUpdateInput:false,
    locale:{ cancelLabel:'Limpiar', applyLabel:'Aplicar', format:'YYYY-MM-DD' },
    opens:'left'
  });
  $r.on('apply.daterangepicker', function(ev, picker){
    $(this).val(picker.startDate.format('YYYY-MM-DD')+' - '+picker.endDate.format('YYYY-MM-DD'));
    tblTeam.draw();
  });
  $r.on('cancel.daterangepicker', function(){ $(this).val(''); tblTeam.draw(); });
  $('#btn_limpiar_filtro').on('click', function(){ $r.val(''); $('#filtro_estado').val(''); tblTeam.draw(); });
  $('#filtro_estado').on('change', ()=> tblTeam.draw());

  // DataTable del equipo
  tblTeam = $('#tblTeam').DataTable({
    responsive: { details: { type: 'inline' } },
    processing: true,
    serverSide: true,
    ajax:{
      url:'php/anticipos_list_team.php',
      type:'POST',
      data: function(d){
        d.rango  = $('#filtro_rango').val();
        d.estado = $('#filtro_estado').val(); // valores 1..4 o vacío
      }
    },
    columns:[
      {data:'folio', width:'70px'},
      {data:'colaborador'},
      {data:'empresa'},
      {data:'fecha_inicio', render:d=> moment(d).format('YYYY-MM-DD')},
      {data:'fecha_fin',    render:d=> moment(d).format('YYYY-MM-DD')},
      {data:'lugar'},
      {data:'monto', render:d=> money(d)},
      {data:'estado', render:id=> badgeEstadoId(id), orderable:false},
      {data:'creado', render:d=> moment(d).fromNow()},
      {data:null, orderable:false, searchable:false, width:'120px', render:(row)=> `
        <div class="btn-group btn-group-sm" role="group">
          <a class="btn btn-outline-secondary" title="Ver" href="anticipo_detalle.php?id=${row.folio}">
            <i class="feather icon-eye"></i>
          </a>
          <a class="btn btn-outline-secondary" title="Editar" href="anticipo_editar.php?id=${row.folio}">
            <i class="feather icon-edit"></i>
          </a>
        </div>`
      }
    ],
    order: [[0,'desc']],
    dom: "<'row mb-3'<'col-sm-12 col-md-6'B><'col-sm-12 col-md-6'f>>" +
         "<'row'<'col-sm-12'tr>>" +
         "<'row mt-3'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
    buttons: [
      {extend:'excelHtml5', className:'btn btn-light', title:'Solicitudes de mi equipo'},
      {extend:'pdfHtml5',   className:'btn btn-light', title:'Solicitudes de mi equipo', orientation:'landscape', pageSize:'A4'},
      {extend:'print',      className:'btn btn-light', title:'Solicitudes de mi equipo'}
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
