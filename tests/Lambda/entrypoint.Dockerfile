# The M0 Lambda image (spike/m0/docker/lambda.Dockerfile, built unchanged from the repo root) with M3's entrypoint:
# moonrise-env merges the config bundle, then execs Lambda's own entrypoint (which runs the RIE locally).
ARG BASE
FROM ${BASE}
COPY handler.php /var/task/moonrise-probe-handler.php
ENTRYPOINT ["/opt/bin/php", "/var/task/vendor/moonrise/laravel/bin/moonrise-env", "exec", "--", "/lambda-entrypoint.sh"]
CMD ["moonrise-probe-handler.php"]
