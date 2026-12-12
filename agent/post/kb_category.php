<?php

// Knowledge Base Categories

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_kb_category'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Creating a category is a write - module_kb level 1 is "Viewing Only"
    enforceUserPermission('module_kb', 2);

    $name = sanitizeInput($_POST['name']);
    $parent_id = intval($_POST['parent_id'] ?? 0);
    $kb_category_client_id = intval($_POST['client_id'] ?? 0);

    // The department comes straight off the POST, so scope it the same way
    // kb_article.php does - 0 is the shared/global bucket and stays unscoped
    if ($kb_category_client_id) {
        enforceClientAccess($kb_category_client_id);
    }

    // IT-DS-96: the parent must be top level, global, or in the same department
    if (!kbCategoryParentOk($mysqli, $parent_id, $kb_category_client_id)) {
        flash_alert("That parent category belongs to another department", 'error');
        redirect();
    }

    $sql_order = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COALESCE(MAX(kb_category_order), -1) + 1 AS next_order FROM kb_categories WHERE kb_category_parent_id = $parent_id"));
    $order = intval($sql_order['next_order']);

    mysqli_query(
        $mysqli,
        "INSERT INTO kb_categories SET
            kb_category_name = '$name',
            kb_category_parent_id = $parent_id,
            kb_category_client_id = $kb_category_client_id,
            kb_category_order = $order"
    );

    $kb_category_id = mysqli_insert_id($mysqli);

    logAction("Knowledge Base", "Create", "$session_name created KB category: $name", $kb_category_client_id, $kb_category_id);

    flash_alert("Category <strong>$name</strong> created");

    redirect();

}

if (isset($_POST['edit_kb_category'])) {

    validateCSRFToken($_POST['csrf_token']);

    // Editing a category is a write, not a read
    enforceUserPermission('module_kb', 2);

    $kb_category_id = intval($_POST['kb_category_id']);
    $name = sanitizeInput($_POST['name']);
    $parent_id = intval($_POST['parent_id'] ?? 0);
    $kb_category_client_id = intval($_POST['client_id'] ?? 0);

    // A category can't be its own parent.
    if ($parent_id == $kb_category_id) {
        $parent_id = 0;
    }

    // IT-DS-96: the category's CURRENT department and the department it is being moved to must both be reachable, and so must the parent's
    $stored_category = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT kb_category_client_id FROM kb_categories WHERE kb_category_id = $kb_category_id"));
    if (!$stored_category) {
        flash_alert("Category not found", 'error');
        redirect();
    }
    if (intval($stored_category['kb_category_client_id'])) {
        enforceClientAccess(intval($stored_category['kb_category_client_id']));
    }
    if ($kb_category_client_id) {
        enforceClientAccess($kb_category_client_id);
    }
    if (!kbCategoryParentOk($mysqli, $parent_id, $kb_category_client_id)) {
        flash_alert("That parent category belongs to another department", 'error');
        redirect();
    }

    mysqli_query(
        $mysqli,
        "UPDATE kb_categories SET
            kb_category_name = '$name',
            kb_category_parent_id = $parent_id,
            kb_category_client_id = $kb_category_client_id
         WHERE kb_category_id = $kb_category_id"
    );

    logAction("Knowledge Base", "Edit", "$session_name edited KB category: $name", $kb_category_client_id, $kb_category_id);

    flash_alert("Category <strong>$name</strong> updated");

    redirect();

}

if (isset($_GET['delete_kb_category'])) {

    validateCSRFToken($_GET['csrf_token']);

    // Deleting a category re-parents articles and sub-categories - full access
    enforceUserPermission('module_kb', 3);

    $kb_category_id = intval($_GET['delete_kb_category']);

    // IT-DS-96: a category of a department the user cannot reach cannot be deleted (it re-parents that department's articles)
    $delete_category_client = intval(getFieldById('kb_categories', $kb_category_id, 'kb_category_client_id'));
    if ($delete_category_client) {
        enforceClientAccess($delete_category_client);
    }

    $kb_category_name = sanitizeInput(getFieldById('kb_categories', $kb_category_id, 'kb_category_name'));

    // Articles and sub-categories fall back to uncategorized / top-level.
    mysqli_query($mysqli, "UPDATE kb_articles SET kb_article_category_id = 0 WHERE kb_article_category_id = $kb_category_id");
    mysqli_query($mysqli, "UPDATE kb_categories SET kb_category_parent_id = 0 WHERE kb_category_parent_id = $kb_category_id");

    mysqli_query($mysqli, "UPDATE kb_categories SET kb_category_archived_at = NOW() WHERE kb_category_id = $kb_category_id");

    logAction("Knowledge Base", "Delete", "$session_name deleted KB category: $kb_category_name");

    flash_alert("Category <strong>$kb_category_name</strong> deleted", 'error');

    redirect();

}
