// jQuery + DataTables (Bootstrap 5 styling) for the admin tables.
// Bundled from npm instead of CDN tags, so Dependabot can see and patch them.
// The inline init scripts in the admin views use the global $, so expose it.
import jQuery from 'jquery';
import 'datatables.net-bs5';
import 'datatables.net-bs5/css/dataTables.bootstrap5.min.css';

window.$ = window.jQuery = jQuery;
