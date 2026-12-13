FROM php:8.3-cli

RUN docker-php-ext-install mysqli

WORKDIR /app
RUN mkdir -p /app/public/api
COPY student.php /app/public/api/student.php

ENV PORT=10000
EXPOSE 10000

CMD ["sh", "-c", "exec php -S 0.0.0.0:${PORT:-10000} -t /app/public"]
