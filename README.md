# NovaPay Support

NovaPay Support is a WordPress plugin for a private administrator inbox and a customer messaging widget. WordPress supplies administrator authentication and REST API security; the plugin stores conversations and message history in dedicated database tables.

## Install

1. Copy the `novapay-support` directory into `wp-content/plugins/`.
2. Activate **NovaPay Support** in the WordPress Plugins screen.
3. Create or edit a public support page and add the `[novapay_support]` shortcode.
4. Open **Atendimento** in the WordPress dashboard to reply to customers.

The plugin requires WordPress 6.4 or newer and PHP 7.4 or newer. It uses the active WordPress database and does not require third-party packages.

## Security and operations

- The inbox and its REST routes require the WordPress `manage_options` capability and use the core REST cookie/nonce checks.
- Conversations move through **Aberta**, **Pendente**, and **Resolvida**. Customer replies reopen a conversation; administrator replies set it to pending; administrators can set any status from the inbox.
- New customer messages are highlighted as unread until opened in the inbox. Optional browser notifications report incoming messages while the inbox is open; read markers are stored per administrator in that browser.
- Customer access uses a cryptographically random bearer token. Only its SHA-256 hash is stored; the token expires after 30 days and is sent in request bodies, never query strings. The customer receives an email link with the token in the URL fragment (not sent to the web server); only WordPress page-ID parameters are retained from the referring page. Access to that mailbox grants access to the conversation.
- Customer write endpoints validate and limit input, include a honeypot, and apply per-IP transient rate limits. Configure HTTPS and reliable WordPress backups before collecting customer data.
- The customer's access token is kept in the current browser tab's `sessionStorage` and can be restored from the emailed link. Customer email ownership is not verified, so the email address must not be treated as proof of identity.
- Inbox updates are polled every 15 seconds. Browser notifications are optional and require the administrator to grant permission; this is not a WebSocket or guaranteed push-notification service.
- The widget and inbox are in Brazilian Portuguese. Administrator access uses WordPress roles and capabilities.

This plugin does not replace a production security review, mail-delivery setup, privacy/retention policy, or operational monitoring. Test it on a staging WordPress site before deployment.
