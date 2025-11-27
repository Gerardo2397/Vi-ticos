<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
if (empty($_SESSION['active'])) { header('Location: ../index.php'); exit; }

$idJefe = (int)($_SESSION['id_usuario'] ?? 0);
require_once dirname(__DIR__) . '/conexion.php';

/* ---------- FOTO (tu patrón) ---------- */
$avatarDefault = '/Connect/assets/images/avatar.png';
$avatarUrl     = $_SESSION['foto'] ?? null;

if (!function_exists('str_starts_with')) {
  function str_starts_with($haystack, $needle){ return substr($haystack,0,strlen($needle))===$needle; }
}
/* Polyfill seguro para mb_strtolower si falta mbstring */
if (!function_exists('mb_strtolower')) {
  function mb_strtolower($str, $enc = null){ return strtolower($str); }
}

if (!$avatarUrl) {
  $stmt = $conexion->prepare("SELECT foto FROM usuarios WHERE id_usuario = ? LIMIT 1");
  $stmt->execute([$idJefe]);
  if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $f = trim((string)$row['foto']);
    if ($f !== '') {
      if (preg_match('#^https?://#i', $f) || str_starts_with($f,'/')) { $avatarUrl = $f; }
      else {
        $UPLOAD_BASE_URL = '/Connect/uploads/';
        $fs = rtrim($_SERVER['DOCUMENT_ROOT'],'/') . $UPLOAD_BASE_URL . ltrim($f,'/');
        $avatarUrl = is_file($fs) ? ($UPLOAD_BASE_URL . ltrim($f,'/')) : $avatarDefault;
      }
    }
  }
}
if (!$avatarUrl) $avatarUrl = $avatarDefault;

/* ---------- Colaboradores a tu cargo + KPIs ---------- */
$sql = "
SELECT
  u.id_usuario,
  CONCAT(u.nombre,' ',u.apaterno) AS nombre,
  COALESCE(p.puesto, '')          AS puesto,
  CASE
    WHEN u.foto IS NULL OR u.foto='' THEN :avatar
    WHEN u.foto REGEXP '^(https?://|/)' THEN u.foto
    ELSE CONCAT('/Connect/uploads/', u.foto)
  END AS foto,
  SUM(CASE WHEN r.id_estado_anticipo = 1 THEN 1 ELSE 0 END) AS aprobados,
  SUM(CASE WHEN r.id_estado_anticipo = 2 THEN 1 ELSE 0 END) AS en_revision,
  SUM(CASE WHEN r.id_estado_anticipo = 3 THEN 1 ELSE 0 END) AS rechazados,
  SUM(CASE WHEN r.id_estado_anticipo = 4 THEN 1 ELSE 0 END) AS comprobados,
  COUNT(r.id_reporte) AS total_reportes
FROM usuarios u
LEFT JOIN reporte r ON r.id_usuario = u.id_usuario
LEFT JOIN rol p ON p.id_rol = u.id_rol
WHERE u.jefe_dir = :jefe
GROUP BY
  u.id_usuario, u.nombre, u.apaterno, p.puesto, u.foto
ORDER BY nombre ASC;
";
$stmt = $conexion->prepare($sql);
$stmt->execute([':jefe'=>$idJefe, ':avatar'=>$avatarDefault]);
$cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Colaboradores</title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=0, minimal-ui">
  <meta http-equiv="X-UA-Compatible" content="IE=edge" />
  <meta name="description" content="Colaboradores a cargo - Viáticos">
  <meta name="keywords" content="viaticos, reportes, colaboradores, jefe">
  <meta name="author" content="Phoenixcoded" />
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">
  <style>
    .card-user {border:0;border-radius:1rem;box-shadow:0 10px 28px rgba(0,0,0,.07);transition:transform .12s ease, box-shadow .12s ease;cursor:pointer;}
    .card-user:hover{transform:translateY(-2px);box-shadow:0 14px 36px rgba(0,0,0,.10);}
    .avatar{width:56px;height:56px;border-radius:50%;object-fit:cover;border:2px solid #f0f2f5;}
    .subtle{color:#6c757d}
    .kpi-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:.35rem}
    .dot-green{background:#28a745}.dot-blue{background:#17a2b8}.dot-red{background:#dc3545}.dot-gray{background:#6c757d}
    .search-wrap{position:relative}
    .search-wrap .feather{position:absolute;left:.75rem;top:50%;transform:translateY(-50%);opacity:.5}
    .search-wrap input{padding-left:2.2rem}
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
                <li class="breadcrumb-item"><a href="index.php"><i class="feather icon-home"></i></a></li>
                <li class="breadcrumb-item">Viáticos</li>
                <li class="breadcrumb-item"><a href="#!">Colaboradores</a></li>
              </ul>
            </div>
          </div>
        </div>
      </div>

      <!-- Controles -->
      <div class="row g-3">
        <div class="col-12">
          <div class="card">
            <div class="card-body d-flex align-items-center flex-wrap">
              <div class="search-wrap mr-3 mb-2">
                <i class="feather icon-search"></i>
                <input id="searchInput" type="text" class="form-control" placeholder="Buscar por nombre, puesto o área...">
              </div>
              <div class="ml-auto small subtle mb-2">
                Mostrando <?= count($cols) ?> colaborador(es) a tu cargo
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Grid de colaboradores -->
      <div class="row" id="cardsGrid">
        <?php if (!$cols): ?>
          <div class="col-12">
            <div class="alert alert-light border">No tienes colaboradores asignados.</div>
          </div>
        <?php endif; ?>

        <?php foreach ($cols as $c):
          $id   = (int)$c['id_usuario'];
          $href = 'detalles.php?user='.$id;
          $puestoArea = $c['puesto'] ?: $c['area'] ?: 'Colaborador';
        ?>
        <div class="col-sm-6 col-md-4 col-lg-3 mb-3 card-item"
             data-name="<?= htmlspecialchars(mb_strtolower($c['nombre'],'UTF-8')) ?>"
             data-meta="<?= htmlspecialchars(mb_strtolower($puestoArea,'UTF-8')) ?>">
          <a href="<?= htmlspecialchars($href) ?>" class="text-reset text-decoration-none">
            <div class="card card-user h-100">
              <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                  <img class="avatar mr-3" src="<?= htmlspecialchars($c['foto']) ?>" alt="avatar">
                  <div>
                    <div class="font-weight-bold"><?= htmlspecialchars($c['nombre']) ?></div>
                    <div class="small subtle"><?= htmlspecialchars($puestoArea) ?></div>
                  </div>
                </div>


                <div class="d-flex flex-wrap small">
                  <div class="mr-3 mb-1"><span class="kpi-dot dot-green"></span>Aprobados: <strong><?= (int)$c['aprobados'] ?></strong></div>
                  <div class="mr-3 mb-1"><span class="kpi-dot dot-blue"></span>Revisión: <strong><?= (int)$c['en_revision'] ?></strong></div>
                  <div class="mr-3 mb-1"><span class="kpi-dot dot-red"></span>Rechazados: <strong><?= (int)$c['rechazados'] ?></strong></div>
                  <div class="mr-3 mb-1"><span class="kpi-dot dot-gray"></span>Comprobados: <strong><?= (int)$c['comprobados'] ?></strong></div>
                </div>

                <hr>
                <div class="d-flex justify-content-between align-items-center">
                  <div class="small subtle">Total solicitudes</div>
                  <div class="font-weight-bold"><?= (int)$c['total_reportes'] ?></div>
                </div>
              </div>
            </div>
          </a>
        </div>
        <?php endforeach; ?>
      </div>
      <!-- /Grid -->

    </div>
  </div>

  <!-- JS -->
  <script src="assets/js/vendor-all.min.js"></script>
  <script src="assets/js/plugins/bootstrap.min.js"></script>
  <script src="assets/js/ripple.js"></script>
  <script src="assets/js/pcoded.min.js"></script>

  <script>
    // Búsqueda en vivo sobre las cards
    (function(){
      const input = document.getElementById('searchInput');
      const items = Array.from(document.querySelectorAll('#cardsGrid .card-item'));
      if(!input || !items.length) return;

      input.addEventListener('input', function(){
        const q = this.value.trim().toLowerCase();
        items.forEach(el => {
          const name = el.getAttribute('data-name') || '';
          const meta = el.getAttribute('data-meta') || '';
          const show = !q || name.includes(q) || meta.includes(q);
          el.style.display = show ? '' : 'none';
        });
      });
    })();
  </script>
</body>
</html>
