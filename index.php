<?php

ob_start(); // buffer output, aby header() fungoval aj z page-includov po navbari

// pred session_start()
ini_set('session.gc_maxlifetime', 60 * 60 * 24 * 7); // 7 dní
//session_save_path('volume1/homes/admin/sessions'); // ← pridaj toto
session_set_cookie_params([
  'lifetime' => 60 * 60 * 24 * 7, // 7 dní
  'path' => '/',
  'httponly' => true,
  'samesite' => 'Lax',
]);

session_start();

if (!isset($_SESSION['permission'])) {
  header('location:login.php');
  exit;
}
include 'includes/conn.php';
require_once 'includes/auth.php';
require_once 'includes/administration_navigation.php';
require_once 'includes/employee_language.php';
require_once 'includes/profile_i18n.php';
require_once 'scripts/kanban/i18n.php';
require_once 'scripts/product_builder/i18n.php';
require_once 'scripts/custom_orders/i18n.php';

if (empty($_GET['page'])) {
  header('Location: index.php?page=profile');
  exit;
}

// Retired catalogue bookmarks now open the shared listing overview.
if ($_GET['page'] === 'product_listing_catalog') {
  header('Location: index.php?page=product_listings');
  exit;
}

$appUserLanguage = currentEmployeeLanguage($conn);
$appLocale = EMPLOYEE_LANGUAGES[$appUserLanguage];
$profileLabels = profileTranslator($appUserLanguage);
$isProductPage = in_array($_GET['page'], ['product_builder', 'product_listings', 'product_controls', 'product_transfers'], true);
$productPageLocale = $isProductPage ? pb_resolve_language($appUserLanguage) : 'en';
$GLOBALS['kbLanguage'] = $_GET['page'] === 'kanban' ? kb_resolve_language($appUserLanguage) : $appLocale;
$pageLocale = 'en';
if (in_array($_GET['page'], ['profile', 'personal_attendance_detail'], true)) {
  $profileLanguage = $appUserLanguage;
  $pageLocale = $appLocale;
} elseif ($_GET['page'] === 'kanban') {
  $pageLocale = kb_language();
} elseif ($isProductPage) {
  $pageLocale = $productPageLocale;
} elseif ($_GET['page'] === 'custom_orders') {
  $pageLocale = employeePageLocale($appUserLanguage, co_locale_override($_GET['help_lang'] ?? null));
}

// Page title mapping - user-friendly names for breadcrumb
$pageLabels = [
  'plastics_dashboard' => 'Dashboard',
  'orders' => 'Orders',
  'order_search' => 'Universal Order Search',
  'order_prepare' => 'Order Queue',
  'scan_form' => 'Scan Items',
  'stock_levels' => 'Stock Levels',
  'items' => 'KP Gen',
  'pato_items' => 'KP Gen Komplet',
  'receiving' => 'Receiving',
  'suppliers' => 'Suppliers',
  'reports' => 'Reports',
  'settings' => 'Settings',
  'users' => 'Users',
  'profile' => $profileLabels('My Profile'),
  'personal_attendance_detail' => $profileLabels('Attendance details'),
  'kanban' => kb_t('My kanban'),
  'social_calendar' => 'Social Media Calendar',
  'kit_diss' => 'Kit Disassembly',
  'add_item' => 'Add New Item',
  'upload_items' => 'ADD / Upload Items',
  'shelves' => 'Shelves List',
  'display_stock' => 'Shelves / PN Stock Overview',
  'search_item' => 'Quick Search',
  'scan_form_out' => 'Scan Out',
  'bulk_scan_in' => 'Scan In',
  'reset_location' => 'Reset Location',
  'relocate_item' => 'Relocate Item',
  'plastics_orders_active' => 'Waiting Plastic Orders',
  'employee' => 'Employee Management',
  'controlls' => 'System Controls',
  'bulk_scan_in_2' => 'A010 Scan IN Form',
  'upload_csv' => 'Upload inventory CSV',
  'inventory_movements' => 'Inventory Movements',
  'plastics_orders_sent' => 'Sent Plastic Orders',
  'plastics_orders_all' => 'All Plastic Orders',
  'historical_movements' => 'Archived Movements',
  'order_prepare_form_out' => 'Prepare Outgoing Order',
  'intake_print_labels' => 'Print Intake Labels',
  'logs' => 'System Logs',
  'calendar' => 'Dochádzka',
  'attendance_databases' => 'Databázy dochádzky',
  'staff_attendance' => 'Staff Attendance',
  'staff_attendance_detail' => 'Staff Attendance Detail',
  'orders_dashboard' => 'Orders Dashboard',
  'year_to_year_statistics' => 'Year to Year Statistics',
  'custom_orders' => co_t('Custom Orders', [], $_GET['page'] === 'custom_orders' ? $pageLocale : 'en'),
  'cleanup' => 'Cleanup',
  'warehouse_fiscal_rollover' => 'Fiškálna uzávierka skladu',
  'holidays' => 'Dovolenky',
  'chat' => 'Interný chat',
  'shoptet_order_download' => 'Shoptet Order Download',
  'status_policies' => 'Status Policies',
  'order_export_reset' => 'Order Export Reset',
  'product_listing_catalog' => 'Product Listing Catalog',
  'product_builder' => pb_t('Product Builder', [], $productPageLocale),
  'product_listings' => pb_t('Listings', [], $productPageLocale),
  'product_controls' => pb_t('Product Controls', [], $productPageLocale),
  'product_transfers' => pb_t('Transfer D-base', [], $productPageLocale),
  'vykaz_prace' => 'Activity Report',
  'accounting_payouts' => 'eBay payouty',
  'accounting_paypal' => 'PayPal platby',
  'accounting_tatra' => 'Tatra B. Payouts',
  'accounting_omega' => 'OMEGA faktúry',
  'access_admin' => 'User Permissions',
  'app_settings' => 'Application Settings',
  'administration' => 'Administration',
  'accounting_omega_export' => 'OMEGA TXT export',
  'accounting_help' => 'Pomocník účtovníctva',
  'modeldata' => 'Motorcycle Model Finder',

  // Add more as needed
];
?>


<!DOCTYPE html>
<html lang="<?= $pageLocale ?>">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">

  <link rel="icon" type="image/png" sizes="32x32" href="/darkscrub/images/favicon-32x32.png?v=2">
  <link rel="icon" type="image/png" sizes="16x16" href="/darkscrub/images/favicon-16x16.png?v=2">
  <link rel="apple-touch-icon" sizes="180x180" href="/darkscrub/images/favicon-180x180.png?v=2">

  <title>
    <?php
    $page = @$_GET['page'];
    $pageTitle = isset($pageLabels[$page]) ? $pageLabels[$page] : ucfirst(str_replace('_', ' ', $page));
    $appName = $appGeneralSettings['app_name'] ?? 'Scrub Production';
    echo htmlspecialchars($pageTitle ? $pageTitle . ' - ' . $appName : $appName, ENT_QUOTES, 'UTF-8');
    ?>
  </title>
  <!-- Google Font: Source Sans Pro -->
  <link rel="stylesheet" href="js/googleapis.css">
  <!-- Font Awesome Icons -->
  <link rel="stylesheet" href="plugins/fontawesome-free/css/all.min.css">
  <!-- overlayScrollbars -->
  <link rel="stylesheet" href="plugins/overlayScrollbars/css/OverlayScrollbars.min.css">
  <!-- JQVMap -->
  <link rel="stylesheet" href="plugins/jqvmap/jqvmap.min.css">
  <!-- Theme style -->
  <link rel="stylesheet" href="dist/css/adminlte.min.css">
  <link rel="stylesheet" href="bootstrap/css/bootstrap.min.css">
  <link rel="stylesheet" href="font-awesome/css/font-awesome.min.css">
  <script src="js/jquery-3.6.0.min.js"></script>
  <!-- Then Bootstrap 3 JS -->
  <script src="js/bootstrap.min.js"></script>
  <style>
    html,
    body {
      font-size: 88%;
      /* or 85% for relative scaling */
    }

    .dataTables_filter {
      text-align: right !important;
    }

    /* ── Globálna oprava: Chrome/Edge autofill/"Last used" ignoruje dark-mode
       farby a vnucuje biele pozadie + biely text. Platí naprieč celým projektom,
       keďže tento súbor sa includuje do každej stránky. ────────────────────── */
    input:-webkit-autofill,
    input:-webkit-autofill:hover,
    input:-webkit-autofill:focus,
    input:-webkit-autofill:active,
    select:-webkit-autofill,
    select:-webkit-autofill:hover,
    select:-webkit-autofill:focus,
    textarea:-webkit-autofill,
    textarea:-webkit-autofill:hover,
    textarea:-webkit-autofill:focus {
      -webkit-text-fill-color: #e0eaf4 !important;
      -webkit-box-shadow: 0 0 0 1000px #243447 inset !important;
      box-shadow: 0 0 0 1000px #243447 inset !important;
      caret-color: #e0eaf4;
      transition: background-color 9999s ease-out 0s;
    }

    /* Firefox */
    input:-moz-autofill,
    textarea:-moz-autofill,
    select:-moz-autofill {
      filter: none;
      background-color: #243447 !important;
      color: #e0eaf4 !important;
    }
  </style>
</head>
<script>
  $(document).ready(function () {

    // Highlight active link
    const active = $('.nav-link.active');

    if (active.length) {

      // Find parent menus and open them
      active
        .closest('.nav-item.has-treeview')
        .addClass('menu-open')
        .children('.nav-link')
        .addClass('active');
    }

  });
</script>

<body
  class="hold-transition dark-mode sidebar-mini sidebar-collapse layout-fixed layout-navbar-fixed layout-footer-fixed">
  <div class="wrapper">

    <!-- Preloader 
    <div class="preloader flex-column justify-content-center align-items-center">
      <img class="animation__wobble" src="dist/img/loading-logo.png" alt="Scrubdesignz Logo" height="60" width="60">
    </div>
-->
    <!-- Navbar -->
    <? include 'includes/navbar.php'; ?>
    <!-- /.navbar -->

    <!-- Main Sidebar Container -->
    <? include 'includes/sidebar.php'; ?>

    <!-- Content Wrapper. Contains page content -->
    <div class="content-wrapper">
      <!-- Content Header (Page header) -->

      <!-- Main content -->
      <section class="content">

        <!-- Default box -->
        <div class="card">
          <div class="card-header">

          </div>
          <div class="card-body">
            <?
            $requestedPage = (string) $_GET['page'];
            $pageFile = __DIR__ . '/includes/' . $requestedPage . '.php';
            if (!preg_match('/^[a-zA-Z0-9_-]+$/', $requestedPage) || !is_file($pageFile)) {
              http_response_code(404);
              echo '<div class="alert alert-danger">Stránka neexistuje.</div>';
            } else {
              $requiredPermission = auth_page_permission($requestedPage);
              $canOpenPage = isset(administrationPages()[$requestedPage])
                ? administrationPageAllowed($requestedPage)
                : ($requiredPermission === null || auth_can($requiredPermission));
              if (!$canOpenPage) {
                http_response_code(403);
                echo '<div class="alert alert-danger">' . ($requestedPage === 'social_calendar' ? 'You do not have permission to access this calendar.' : 'Na túto stránku nemáte oprávnenie.') . '</div>';
              } else {
                include $pageFile;
              }
            }
            ?>
          </div>
          <!-- /.card-body -->
          <!-- ukončenie hlavného tabu -->

          <!-- <div class="card-footer">
          Footerr
        </div> -->

          <!-- /.card-footer-->
        </div>
        <!-- /.card -->

      </section>
      <!-- /.content -->
    </div>
    <!-- /.content-wrapper -->

    <footer class="main-footer">
      <div class="float-right d-none d-sm-block">
        <b>Version</b> 3.2.0
      </div>
      <strong>Copyright &copy; 2014-2026 <a href="https://scrubdesignz.com">SCRUBDESIGNZ</a>.</strong> All rights
      reserved.
    </footer>

    <!-- Control Sidebar -->
    <aside class="control-sidebar control-sidebar-dark menu-open">
      <!-- Control sidebar content goes here -->
    </aside>
    <!-- /.control-sidebar -->
  </div>
  <!-- ./wrapper -->

  <!-- jQuery -->
  <?
  if (isset($_GET['page']) && $_GET['page'] !== 'kit_diss') {
    echo '<script src="plugins/jquery/jquery.min.js"></script>';
  }
  ?>
  <!-- jQuery UI 1.11.4 -->
  <script src="plugins/jquery-ui/jquery-ui.min.js"></script>
  <!-- Resolve conflict in jQuery UI tooltip with Bootstrap tooltip -->
  <script>  $.widget.bridge('uibutton', $.ui.button)</script>
  <!-- Bootstrap 4 -->
  <script src="plugins/bootstrap/js/bootstrap.bundle.min.js"></script>
  <!-- ChartJS -->
  <script src="plugins/chart.js/Chart.min.js"></script>
  <!-- Sparkline -->
  <script src="plugins/sparklines/sparkline.js"></script>
  <!-- JQVMap -->
  <script src="plugins/jqvmap/jquery.vmap.min.js"></script>
  <script src="plugins/jqvmap/maps/jquery.vmap.world.js"></script>
  <script src="plugins/jqvmap/maps/jquery.vmap.usa.js"></script>
  <!-- jQuery Knob Chart -->
  <script src="plugins/jquery-knob/jquery.knob.min.js"></script>
  <!-- daterangepicker -->
  <script src="plugins/moment/moment.min.js"></script>
  <script src="plugins/daterangepicker/daterangepicker.js"></script>
  <!-- Tempusdominus Bootstrap 4 -->
  <script src="plugins/tempusdominus-bootstrap-4/js/tempusdominus-bootstrap-4.min.js"></script>
  <!-- Summernote -->
  <script src="plugins/summernote/summernote-bs4.min.js"></script>
  <!-- overlayScrollbars -->
  <script src="plugins/overlayScrollbars/js/jquery.overlayScrollbars.min.js"></script>
  <!-- AdminLTE App -->
  <script src="dist/js/adminlte.js"></script>
  <!-- AdminLTE for demo purposes -->
  <script src="dist/js/demo.js"></script>
  <!-- AdminLTE dashboard demo (This is only for demo purposes) -->
  <script src="dist/js/pages/dashboard.js"></script>


  <!-- DataTables  & Plugins -->
  <script src="plugins/datatables/jquery.dataTables.min.js"></script>
  <script src="plugins/datatables-bs4/js/dataTables.bootstrap4.min.js"></script>
  <script src="plugins/datatables-responsive/js/dataTables.responsive.min.js"></script>
  <script src="plugins/datatables-responsive/js/responsive.bootstrap4.min.js"></script>
  <script src="plugins/datatables-buttons/js/dataTables.buttons.min.js"></script>
  <script src="plugins/datatables-buttons/js/buttons.bootstrap4.min.js"></script>
  <script src="plugins/jszip/jszip.min.js"></script>
  <script src="plugins/pdfmake/pdfmake.min.js"></script>
  <script src="plugins/pdfmake/vfs_fonts.js"></script>
  <script src="plugins/datatables-buttons/js/buttons.html5.min.js"></script>
  <script src="plugins/datatables-buttons/js/buttons.print.min.js"></script>
  <script src="plugins/datatables-buttons/js/buttons.colVis.min.js"></script>

  <!-- Page specific script -->
  <?
  include('js/datatable.js')
    ?>
  <style>
    /* ✅ Tempus Dominus timepicker: center 09 : 09 : 32 under arrows */
    .bootstrap-datetimepicker-widget .timepicker-picker table td,
    .bootstrap-datetimepicker-widget .timepicker-picker table th {
      text-align: center !important;
      vertical-align: middle !important;
      padding-left: 0 !important;
      padding-right: 0 !important;
    }

    /* KEY FIX: spans must not be inline, or width won't apply */
    .bootstrap-datetimepicker-widget .timepicker-hour,
    .bootstrap-datetimepicker-widget .timepicker-minute,
    .bootstrap-datetimepicker-widget .timepicker-second {
      display: inline-block !important;
      /* <-- THIS fixes your screenshot */
      width: 54px !important;
      /* keep official width */
      text-align: center !important;
      margin: 0 auto !important;
    }

    /* Make ":" column not push layout oddly */
    .bootstrap-datetimepicker-widget td.separator {
      width: 16px !important;
      padding: 0 !important;
      text-align: center !important;
    }

    /* Center the arrow buttons too */
    .bootstrap-datetimepicker-widget .timepicker-picker a.btn {
      display: inline-flex !important;
      justify-content: center !important;
      align-items: center !important;
      width: 54px !important;
      /* match number width */
      color: #e4e6eb !important;
    }
  </style>
</body>
<script>
  $(document).ready(function () {

    // Mark active links
    const activeLink = $('.nav-link.active');

    if (activeLink.length) {
      // Open all parent treeviews
      activeLink.parents('li.has-treeview').addClass('menu-open');

      // Highlight parent headers
      activeLink.parents('li.has-treeview').children('.nav-link').addClass('active');
    }

  });
</script>
<?php ob_end_flush(); ?>
</html>
