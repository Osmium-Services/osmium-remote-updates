# Osmium Remote Updates

Lets an AI assistant connected over MCP update this site's installed services to their latest Store release.

Admin: Services > Remote Updates (site admin only). A status and one Activate / Deactivate button. Inactive after install.

While active, a radio-waves icon shows in the admin navbar (`admin.status_icons`): green when MCP changes are on, amber and crossed through when they are off, so nothing can update. It links to this page.

## The `service_update` tool

Arguments: `service` (id) and `version` (exact). It calls core's `ServiceInstaller::updateFromGithub`, as the Store's Update button does, and writes the same changelog entry under the app's name.

It is refused unless all of these hold:

- Remote Updates is active.
- `mcp.writesEnabled` is on and the app was approved with permission to make changes (core's rules).
- The app was approved by the site admin (`site.adminEmail`), as the Store is.
- The service is installed from the Store, the version is newer, and it is the release the Store lists.
- The release needs no service the site lacks (core would install it).
- No other remote update is running. The admin Store does not take this lock.

A failed update restores the previous files. A partly applied migration is not undone.

It can update itself. The running request keeps its old code in memory, and core puts the old files back if the new release fails.

Switching MCP changes on also exposes every other write tool the site offers.

## Data

The settings file `app/config/services/osmium-remote-updates.json.php`. No tables.
