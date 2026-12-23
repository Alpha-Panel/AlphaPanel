FROM n8nio/n8n:2.50.18

USER root

# n8n image'in bazen distroless geldiği için paket yöneticisi olmayabiliyor.
# O yüzden docker-cli'yi resmi imajdan "static binary" olarak kopyalıyoruz
# (download.docker.com'dan indirme bazı sunucularda zaman aşımına uğruyor).
COPY --from=docker:29.7.2-cli /usr/local/bin/docker /usr/local/bin/docker

USER node
