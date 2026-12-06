#!/bin/sh
# Start bazy, import database.sql przy pierwszym uruchomieniu, potem Apache.
set -e

# Wyjście skryptu do pliku - zapis na stdout w Cloudflare Containers potrafił
# przerwać skrypt (set -e), przez co kontener od razu się wyłączał.
exec >> /var/log/msygnalista-start.log 2>&1

# Gdy start się nie uda, kontener się nie wyłącza, tylko pokazuje ogólny komunikat.
# Szczegóły zostają w /var/log/msygnalista-start.log w kontenerze (nie publikujemy logów bazy).
awaria() {
    echo "[start] blad uruchamiania"
    tail -40 /var/log/mysql/error.log 2>/dev/null || true
    mkdir -p /awaria
    printf '<?php http_response_code(503); header("Content-Type: text/plain; charset=utf-8"); echo "mSygnalista: serwis chwilowo niedostepny.";' > /awaria/index.php
    exec php -S 0.0.0.0:80 -t /awaria
}
trap awaria EXIT

mkdir -p /run/mysqld
mkdir -p /var/log/mysql
chown mysql:mysql /run/mysqld /var/log/mysql

echo "[start] uruchamiam MariaDB"
# bez natywnego AIO - w sandboxie Cloudflare io_uring/libaio może nie działać
mysqld_safe --bind-address=127.0.0.1 --skip-name-resolve \
    --innodb-use-native-aio=0 --log-error=/var/log/mysql/error.log &

for i in $(seq 1 90); do
    mysqladmin ping --silent 2>/dev/null && break
    sleep 1
done

if ! mysqladmin ping --silent 2>/dev/null; then
    echo "[start] MariaDB nie wystartowała"
    exit 1
fi
echo "[start] MariaDB działa"

if [ ! -f /var/www/html/config/config.php ]; then
    HASLO=$(php -r 'echo bin2hex(random_bytes(16));')
    SEKRET=$(php -r 'echo bin2hex(random_bytes(32));')

    # database.sql nie zakłada bazy (na hostingu robi się to w panelu), więc tworzymy ją tutaj
    if ! mysql -e "USE msygnalista" 2>/dev/null; then
        mysql -e "CREATE DATABASE msygnalista CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        mysql msygnalista < /var/www/html/database/database.sql
    fi

    mysql -e "CREATE USER IF NOT EXISTS 'msygnalista'@'127.0.0.1' IDENTIFIED BY '$HASLO';
              ALTER USER 'msygnalista'@'127.0.0.1' IDENTIFIED BY '$HASLO';
              GRANT SELECT, INSERT, UPDATE, DELETE, EXECUTE ON msygnalista.* TO 'msygnalista'@'127.0.0.1';"

    cat > /var/www/html/config/config.php <<CFG
<?php
return [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'msygnalista',
    'username' => 'msygnalista',
    'password' => '$HASLO',
    'sekret' => '$SEKRET',
    'adres_strony' => 'https://msygnalista.feejd.space',
];
CFG
    chown root:www-data /var/www/html/config/config.php
    chmod 640 /var/www/html/config/config.php
fi

echo "[start] uruchamiam Apache"
trap - EXIT
exec apache2-foreground
