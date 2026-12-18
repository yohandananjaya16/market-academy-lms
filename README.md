# Market Academy LMS

A PHP and SQLite training portal for supermarket teams. Super admins create courses by designation, add ordered materials, then publish. Learners complete videos, documents, quizzes and exams in sequence. Admins can review progress and rankings.

## Local setup

Use PHP 8.2 or newer with PDO SQLite. Serve only the public directory. Keep the SQLite database outside the web root.

In Bash, from the repository root, run the following commands. Enter a unique, strong password when prompted.

```bash
read -rsp "Initial owner password: " pw
export LMS_ADMIN_HASH="$(printf '%s' "$pw" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);')"
unset pw
php -S 127.0.0.1:8765 -t public
```

Open http://127.0.0.1:8765 and sign in as **owner**. After the first successful login, remove LMS_ADMIN_HASH from the environment and restart PHP. The app uses .staff-academy/learn.db in the repository root by default. Set LMS_DIR to a private writable absolute directory for persistent storage.

## Hosting

Use HTTPS and a production PHP web server. Set the document root to public. Configure the initial password hash in the server environment as above. Keep database backups private. YouTube previews require internet access and embedding permission. Playback tracking cannot prevent extraction of public video URLs.

## Workflow

1. Create designations and student accounts under People.
2. Create a draft course and choose its audience.
3. Add videos, PDF files or HTTPS document links, quizzes and exams in the desired order.
4. Publish the course. Each assessment awards its points once on a full score.

This source distribution contains no live accounts, student records or course content.
