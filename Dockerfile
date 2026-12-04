FROM php:8.2-apache

# Install PHP extensions required for MySQL connectivity
RUN docker-php-ext-install pdo pdo_mysql

# Enable Apache URL rewriting
RUN a2enmod rewrite

# Set the application directory
WORKDIR /var/www/html

# Copy the entire AIMS project into Apache's web directory
COPY . /var/www/html/

# Set appropriate file permissions
RUN chown -R www-data:www-data /var/www/html

# Apache listens on port 80
EXPOSE 80