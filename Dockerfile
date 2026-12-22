FROM php:8.2-cli

WORKDIR /app
COPY . /app

RUN mkdir -p /app/data

EXPOSE 8000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-8000} -t public public/router.php"]
