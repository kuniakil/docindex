# The Nextcloud app as an image, so that an initContainer can unpack it into
# custom_apps/<APP_ID> without the Nextcloud image carrying anything.
FROM alpine:3.20

ARG APP_ID=docindex

ENV TZ=Asia/Taipei

RUN apk add --no-cache tzdata

COPY appinfo/ /app/appinfo/
COPY lib/ /app/lib/
COPY templates/ /app/templates/
COPY js/ /app/js/
COPY l10n/ /app/l10n/
COPY img/ /app/img/

# The archive layout Nextcloud expects: the app id as the top directory.
RUN mkdir -p "/out/$APP_ID" && cp -a /app/. "/out/$APP_ID/"

FROM alpine:3.20

ENV TZ=Asia/Taipei

RUN apk add --no-cache tzdata

COPY --from=0 /out/ /out/
CMD ["sleep", "infinity"]
