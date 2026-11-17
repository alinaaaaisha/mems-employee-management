<?php
/**
 * global_search.php - superseded by search.php.
 *
 * This page had three faults that made it unusable:
 *   1. It called currentUser(), which does not exist anywhere in the
 *      codebase - the function is getCurrentUser(). Fatal error on load.
 *   2. It queried claims.claim_type, a column the claims table does not
 *      have; the real columns are title and description.
 *   3. It applied NO permission checks, so any staff member could read
 *      every employee record, claim and leave reason in the company.
 *
 * search.php does the same job with role scoping and multi-keyword
 * matching. This file forwards to it so existing links keep working.
 */
require_once 'config.php';

$q = $_GET['q'] ?? '';
redirect('search.php' . ($q !== '' ? '?q=' . urlencode($q) : ''));
