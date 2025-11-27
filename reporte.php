<?php
// reporte_departamentos.php
declare(strict_types=1);
session_start();
if (empty($_SESSION['active'])) { header('Location: ../index.php'); exit; }

require_once dirname(__DIR__) . '/conexion.php';
$pdo = $conexion;
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("SET NAMES utf8mb4");

function money_mx($n){ return '$'.number_format((float)$n, 2, '.', ',').' MXN'; }

/* ===== helper: existe columna ===== */
function col_exists(PDO $pdo, string $table, string $col): bool {
  $st = $pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
  $st->execute([$table, $col]);
  return (bool)$st->fetchColumn();
}

/* ===== Detección de campo "departamento" ===== */
$deptSelect = "COALESCE(u.jefe_dir,'(Sin grupo)')";
$deptAlias  = "departamento";
$deptJoin   = "";
$deptGroup  = $deptSelect;

if (col_exists($pdo, 'usuarios', 'departamento')) {
  $deptSelect = "COALESCE(u.departamento,'(Sin departamento)')";
  $deptGroup  = $deptSelect;
} elseif (col_exists($pdo, 'usuarios', 'id_dpto') && col_exists($pdo, 'departamento', 'id_dpto')) {
  $label = col_exists($pdo,'departamento','departamento') ? 'departamento' :
          (col_exists($pdo,'departamento','nombre') ? 'nombre' : 'departamento');
  $deptSelect = "COALESCE(d.$label,'(Sin departamento)')";
  $deptJoin   = " LEFT JOIN departamento d ON d.id_dpto = u.id_dpto ";
  $deptGroup  = $deptSelect;
}

/* ===== Filtros ===== */
$hoy   = (new DateTime('today'))->format('Y-m-d');
$desde = $_GET['desde'] ?? (new DateTime('first day of this month'))->format('Y-m-d');
$hasta = $_GET['hasta'] ?? $hoy;
$hastaEnd = $hasta . ' 23:59:59';

/* ===== Filtro de estado flexible ===== */
$condEstado = " AND (r.id_estado_anticipo IS NULL OR r.id_estado_anticipo IN (0,1,2,3,4,5,6,7,8,9,10)) ";

/* ===== Consulta (por fecha_creacion) ===== */
$sql = "
SELECT
  $deptSelect AS $deptAlias,
  COALESCE(u.id_usuario, r.id_usuario) AS id_usuario,
  COALESCE(CONCAT(u.nombre,' ',u.apaterno), CONCAT('Usuario #', r.id_usuario)) AS empleado,
  COUNT(r.id_reporte) AS anticipos,
  SUM(
    CASE 
      WHEN r.final IS NOT NULL AND r.final <> 0 THEN r.final
      ELSE CAST(REPLACE(REPLACE(REPLACE(r.total,' ',''),',','.'), '..','.') AS DECIMAL(12,2))
    END
  ) AS total_anticipos
FROM reporte r
LEFT JOIN usuarios u ON u.id_usuario = r.id_usuario
$deptJoin
WHERE r.fecha_creacion BETWEEN :desde AND :hastaEnd
  $condEstado
GROUP BY $deptGroup,
         COALESCE(u.id_usuario, r.id_usuario),
         COALESCE(CONCAT(u.nombre,' ',u.apaterno), CONCAT('Usuario #', r.id_usuario))
ORDER BY $deptAlias, empleado
";
$st = $pdo->prepare($sql);
$st->execute([':desde'=>$desde, ':hastaEnd'=>$hastaEnd]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

/* Agrupar para render */
$porDepto = [];
foreach ($rows as $r) { $porDepto[$r['departamento']][] = $r; }
?>
<!doctype html>
<html lang="es">
<head>
  <title>Viáticos | Reporte por Departamento</title>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="icon" href="assets/images/favicon.ico" type="image/x-icon">
  <link rel="stylesheet" href="assets/css/style.css">
  <style>
    .card-soft{border:0;border-radius:1rem;box-shadow:0 10px 28px rgba(0,0,0,.07);}
    .table-clean th{font-weight:600;color:#6c757d;text-transform:uppercase;font-size:.78rem}
    .badge-soft{background:#f3f5f7;border:1px solid #e9ecef;color:#495057;border-radius:999px;padding:.2rem .6rem}
    .btn-pill{border-radius:999px}
    .depto-title{font-weight:700;font-size:1.05rem;margin:.75rem 0}
    .tot-row{background:#fafbfc}
  </style>
</head>
<body>
  <div class="loader-bg"><div class="loader-track"><div class="loader-fill"></div></div></div>
  <?php include "assets/nav.php" ?>

  <div class="pcoded-main-container">
    <div class="pcoded-content">
      <div class="page-header">
        <div class="page-block">
          <div class="row align-items-center">
            <div class="col-md-12">
              <div class="page-header-title">
                <h5 class="m-b-10">Reporte por departamento</h5>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Filtros -->
      <div class="row">
        <div class="col-12">
          <div class="card card-soft">
            <div class="card-body">
              <form class="row g-2 align-items-end" method="get" action="">
                <div class="col-sm-3">
                  <label class="form-label">Desde</label>
                  <input type="date" name="desde" class="form-control" value="<?= htmlspecialchars($desde) ?>">
                </div>
                <div class="col-sm-3">
                  <label class="form-label">Hasta</label>
                  <input type="date" name="hasta" class="form-control" value="<?= htmlspecialchars($hasta) ?>">
                </div>
                <div class="col-sm-3">
                  <button class="btn btn-primary btn-pill">Aplicar</button>
                  <a class="btn btn-light btn-pill" href="?">Reset</a>
                </div>
                <div class="col-sm-3 text-sm-end">
                  <span class="badge-soft">Periodo: <?= htmlspecialchars($desde) ?> a <?= htmlspecialchars($hasta) ?></span>
                </div>
              </form>
            </div>
          </div>
        </div>
      </div>

      <!-- Tabla por departamento -->
      <?php if (empty($porDepto)): ?>
        <div class="alert alert-info">Sin resultados en el periodo seleccionado.</div>
      <?php else: ?>
        <?php foreach ($porDepto as $depto => $list):
          $totA = 0; $totM = 0.0;
          foreach ($list as $r){ $totA += (int)$r['anticipos']; $totM += (float)$r['total_anticipos']; }
        ?>
          <div class="card card-soft mb-3">
            <div class="card-body">
              <div class="depto-title"><?= htmlspecialchars($depto) ?></div>
              <div class="table-responsive">
                <table class="table table-clean align-middle">
                  <thead>
                    <tr>
                      <th style="width:38%">Empleado</th>
                      <th class="text-center" style="width:12%">Anticipos</th>
                      <th class="text-end" style="width:20%">Total anticipos</th>
                      <th style="width:30%"></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($list as $r): ?>
                    <tr>
                      <td><?= htmlspecialchars($r['empleado']) ?></td>
                      <td class="text-center"><span class="badge-soft"><?= (int)$r['anticipos'] ?></span></td>
                      <td class="text-end"><?= money_mx((float)$r['total_anticipos']) ?></td>
                      <td class="text-end">
                        <button 
                          class="btn btn-outline-primary btn-sm btn-pill ver-comprobaciones"
                          data-user="<?= (int)$r['id_usuario'] ?>"
                          data-name="<?= htmlspecialchars($r['empleado']) ?>"
                          data-desde="<?= htmlspecialchars($desde) ?>"
                          data-hasta="<?= htmlspecialchars($hasta) ?>"
                        >Ver comprobaciones</button>
                      </td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="tot-row">
                      <td class="fw-bold text-end">Total <?= htmlspecialchars($depto) ?></td>
                      <td class="text-center fw-bold"><?= (int)$totA ?></td>
                      <td class="text-end fw-bold"><?= money_mx($totM) ?></td>
                      <td></td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

    </div>
  </div>

  <!-- Modal Detalle -->
  <div class="modal fade" id="modalDetalle" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title">Comprobaciones de <span id="md-nombre"></span></h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body">
          <div id="md-body">Cargando…</div>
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
  document.addEventListener('click', function(e){
    const btn = e.target.closest('.ver-comprobaciones');
    if(!btn) return;
    const uid = btn.dataset.user;
    const name = btn.dataset.name;
    const desde = btn.dataset.desde;
    const hasta = btn.dataset.hasta;

    document.getElementById('md-nombre').textContent = name;
    document.getElementById('md-body').innerHTML = 'Cargando…';

    const m = new bootstrap.Modal(document.getElementById('modalDetalle'));
    m.show();

    fetch('php/viaticos_ajax_comprobaciones.php', {
      method:'POST',
      headers:{'Content-Type':'application/x-www-form-urlencoded'},
      body: new URLSearchParams({ uid, desde, hasta })
    })
    .then(r => r.text())
    .then(html => { document.getElementById('md-body').innerHTML = html; })
    .catch(err => {
      document.getElementById('md-body').innerHTML = '<div class="alert alert-danger">Error cargando comprobaciones.</div>';
      console.error(err);
    });
  });
  </script>
</body>
</html>
