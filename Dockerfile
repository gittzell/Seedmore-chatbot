FROM wordpress:latest

# Update CA certificates
RUN apt-get update && \
    apt-get install -y --no-install-recommends ca-certificates && \
    update-ca-certificates && \
    rm -rf /var/lib/apt/lists/*

# Fix OpenSSL 3.x "unexpected eof" bug that breaks TLS connections
# from Docker Desktop on Mac by capping TLS to 1.2
RUN sed -i '/^\[system_default_sect\]/a MaxProtocol = TLSv1.2' /etc/ssl/openssl.cnf
