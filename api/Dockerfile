FROM php:8.3-cli-alpine

WORKDIR /app

COPY public /app/public

EXPOSE 8080

CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
