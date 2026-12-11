# Image bawaan untuk tes PHP sederhana dan proyek Python yang memakai pytest.
FROM php:8.4-cli-alpine

RUN apk add --no-cache python3 py3-pytest

WORKDIR /tmp
USER 65534:65534
COPY run-tests.sh /usr/local/bin/run-tests.sh
ENTRYPOINT ["/bin/sh", "/usr/local/bin/run-tests.sh"]
