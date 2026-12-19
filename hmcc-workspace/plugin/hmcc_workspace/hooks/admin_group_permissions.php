<?php
/**
 * Expose HMCC Workspace capability permissions on the admin group
 * permissions page (ResourceSpace 11 plugin hook: additionalperms).
 *
 * Pattern mirrors plugins/rse_workflow/hooks/admin_group_permissions.php.
 */
function HookHmcc_workspaceAdmin_group_permissionsAdditionalperms()
{
    ?>
    <tr class="ListviewTitleStyle">
      <th colspan="3" class="permheader"><?php echo escape("HMCC Workspace"); ?></th>
    </tr>
    <?php
    DrawOption("hmcc_manage_events", "Manage HMCC events (create, finalize, reopen)");
    DrawOption("hmcc_review", "Review and decide HMCC review items");
    DrawOption("hmcc_people_manage", "Manage HMCC people and face clusters");
    DrawOption("hmcc_action_review", "Review and approve HMCC action suggestions");
    DrawOption("hmcc_job_admin", "Administer HMCC background jobs and quarantine");
}
