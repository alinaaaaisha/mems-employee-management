<?php
/**
 * register.php - Pendaftaran awam DITUTUP.
 *
 * Akaun pekerja kini dicipta oleh admin melalui manage_users.php,
 * menggunakan NRIC sebagai kata laluan permulaan.
 *
 * Fail ini dikekalkan supaya sebarang pautan lama atau penanda buku
 * tidak menghasilkan ralat 404. Borang lama telah dibuang sepenuhnya
 * kerana ia merujuk lajur users.department yang sudah digugurkan.
 */

require_once 'config.php';

if (isLoggedIn() && isAdmin()) {
    redirect('manage_users.php');
}

redirect('login.php');
