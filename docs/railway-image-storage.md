# Persisting room photos on Railway

BoardEase stores room image files on Laravel's `public` disk at
`storage/app/public/rooms/{room-id}/`. `public/storage` is the web-accessible
symlink created during the backend Docker build.

Railway containers can be replaced during a deploy. To keep uploaded files across
deploys, attach a Railway Volume to the backend service and set its mount path to:

```text
/var/www/html/storage/app/public
```

Keep `FILESYSTEM_DISK=public` and set `APP_URL` to the backend's public HTTPS URL.
The database stores relative disk paths, so changing the public host does not
require changing image records. Do not mount over `/var/www/html/public/storage`;
that path is the symlink used to serve files from the mounted Laravel storage.

If no persistent volume is mounted, images may work until the next container
replacement, but the container filesystem is not durable storage.
