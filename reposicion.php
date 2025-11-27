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
                <h5 class="m-b-10">Reposición de Gastos</h5>
              </div>
            </div>
          </div>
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

</body>
</html>
