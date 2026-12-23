FROM php:8.4-cli

RUN apt-get update && apt-get install -y git libzip-dev zip zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

# Code coverage driver (phpunit.xml.dist always generates a coverage report;
# without a driver PHPUnit reports a warning and exits with code 1)
RUN apt-get update && apt-get install -y --no-install-recommends $PHPIZE_DEPS \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:latest /usr/bin/composer /usr/local/bin/composer

RUN groupadd -g 1000 jsonld && \
    useradd -m -u 1000 -g jsonld -G www-data -s /bin/bash jsonld

# Helper script to avoid git warning about different owners of the project directory.
COPY ./entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /home/jsonld/code

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
