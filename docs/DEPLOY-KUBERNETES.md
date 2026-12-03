# Deploying docindex on Kubernetes

How to run this fork on a Kubernetes cluster: the OCR service as an ordinary
container next to Nextcloud, and the app itself inside the Nextcloud pod,
added by an init container so that the Nextcloud image stays the official one.

The examples use the `nextcloud/nextcloud` Helm chart and Kustomize for the
service. The same shape works with other tools; what matters is the three
invariants at the end of this page.

- [Architecture](#architecture)
- [1. The OCR service](#1-the-ocr-service)
- [2. The app inside Nextcloud](#2-the-app-inside-nextcloud)
- [3. Configuration](#3-configuration)
- [4. Indexing](#4-indexing)
- [5. Verifying a deployment](#5-verifying-a-deployment)
- [6. Releasing a new app version](#6-releasing-a-new-app-version)
- [7. Upgrading Nextcloud](#7-upgrading-nextcloud)
- [Pitfalls](#pitfalls)
- [Invariants](#invariants)

---

## Architecture

```
                        ┌───────────────────────────────┐
   helm upgrade         │  nextcloud pod                │
   ───────────────────▶ │   initContainer: install-docindex
                        │     unpacks the app image      │
                        │     into custom_apps/docindex  │
                        │   container: nextcloud         │
                        │     serves the app             │
                        └───────────────┬───────────────┘
                                        │ POST /v1/extract
                                        │ POST /v1/ocr
                                        │ Authorization: Bearer <token>
                                        ▼
                        ┌───────────────────────────────┐
   kubectl apply -k    │  docindex-sidecar (ns docindex)│
                        │   PP-OCRv5 mobile, CPU only    │
                        │   stateless, no volume needed  │
                        └───────────────────────────────┘
```

Both parts are needed: the app knows what to read and what to search, the
service does the recognition. The service can be replaced by any HTTP service
that speaks the same contract.

---

## 1. The OCR service

The service is a stateless container. It needs a token and nothing else; the
models are baked into the image.

### 1.1 The manifests

```yaml
# namespace.yaml
apiVersion: v1
kind: Namespace
metadata:
  name: docindex
```

```yaml
# deployment.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: docindex-sidecar
  namespace: docindex
spec:
  replicas: 1
  selector:
    matchLabels:
      app.kubernetes.io/name: docindex
      app.kubernetes.io/component: sidecar
  template:
    metadata:
      labels:
        app.kubernetes.io/name: docindex
        app.kubernetes.io/component: sidecar
    spec:
      containers:
        - name: sidecar
          image: ghcr.io/kuniakil/docindex-sidecar:<tag>
          imagePullPolicy: IfNotPresent
          ports:
            - name: http
              containerPort: 8080
          env:
            - name: OCR_TOKEN
              valueFrom:
                secretKeyRef:
                  name: docindex-sidecar
                  key: token
            - name: OCR_THREADS
              value: "2"
            - name: OCR_MAX_SIDE
              value: "1600"
            - name: OCR_IDLE_SECONDS
              value: "300"
          resources:
            requests:
              cpu: 100m
              memory: 512Mi
            limits:
              cpu: "2"
              memory: 1Gi
          readinessProbe:
            httpGet:
              path: /healthz
              port: http
            initialDelaySeconds: 5
            periodSeconds: 10
          livenessProbe:
            httpGet:
              path: /healthz
              port: http
            initialDelaySeconds: 30
            periodSeconds: 30
          securityContext:
            runAsNonRoot: true
            runAsUser: 10001
            allowPrivilegeEscalation: false
            readOnlyRootFilesystem: true
            capabilities:
              drop: ["ALL"]
          volumeMounts:
            - name: tmp
              mountPath: /tmp
      volumes:
        - name: tmp
          emptyDir:
            medium: Memory
            sizeLimit: 128Mi
```

```yaml
# service.yaml
apiVersion: v1
kind: Service
metadata:
  name: docindex-sidecar
  namespace: docindex
spec:
  selector:
    app.kubernetes.io/name: docindex
    app.kubernetes.io/component: sidecar
  ports:
    - name: http
      port: 8080
      targetPort: http
```

### 1.2 The token

The same secret must reach both sides: the service reads it from the
environment, the app reads it from its own settings.

```bash
kubectl --context <cluster> -n docindex create secret generic docindex-sidecar \
  --from-literal=token="$(openssl rand -hex 24)"
```

### 1.3 Apply it

```bash
kubectl --context <cluster> apply -k overlays/<environment>
```

> Always apply the overlay, never the base directory. The overlay is where the
> environment specific image tag and the namespace patches live; applying the
> base skips them.

---

## 2. The app inside Nextcloud

The app files are shipped as an image and unpacked into the Nextcloud
installation by an init container. The Nextcloud image itself is untouched.

### 2.1 The app image

The image contains the app directory at `/out/docindex`, so that
`cp -a /out/docindex/. <target>/` yields the app directory.

```dockerfile
FROM alpine
COPY . /out/docindex
```

Build and push it from the `docindex.yml` workflow of this repository.

### 2.2 The Helm values

```yaml
nextcloud:
  extraInitContainers:
    - name: install-docindex
      # The tag has to change with every release of the app: with
      # imagePullPolicy: IfNotPresent the node keeps the image it already has,
      # even when the same tag was rebuilt.
      image: ghcr.io/kuniakil/docindex-app:<tag>
      imagePullPolicy: IfNotPresent
      command: ["sh", "-c"]
      args:
        - |
          set -e
          mkdir -p /var/www/html/custom_apps/docindex
          cp -a /out/docindex/. /var/www/html/custom_apps/docindex/
          chown -R 33:33 /var/www/html/custom_apps/docindex
          test -f /var/www/html/custom_apps/docindex/appinfo/info.xml
      volumeMounts:
        - name: nextcloud-main
          mountPath: /var/www/html/custom_apps
          subPath: custom_apps
```

Two details matter here:

- The init container mounts the **whole** `custom_apps` subPath, not
  `custom_apps/docindex`. When kubelet creates a nested subPath directory it
  does so as `root:root 0755` and the `chown` fails; with the whole directory
  the init container creates and owns the app directory itself.
- `chown -R 33:33` is the uid/gid of `www-data` in the official Nextcloud
  image.

The app lives on the persistent volume, so it survives a restart of the pod
and is not lost when the Nextcloud container is replaced.

### 2.3 Deploy

```bash
helm --kube-context <cluster> history nextcloud -n nextcloud      # note the revision
helm --kube-context <cluster> upgrade nextcloud -n nextcloud \
  --reuse-values --atomic --wait
```

`--atomic` rolls the deployment back if the new revision does not become
ready. Always note the revision before the upgrade, so a rollback is one
command.

> Nextcloud is a Helm release. Do not `kubectl apply` its manifests — that
> breaks the selectors and the ingress.

---

## 3. Configuration

From inside the Nextcloud container (as `www-data`):

```bash
occ config:app:set docindex ocr_url --value=http://docindex-sidecar.docindex.svc.cluster.local:8080
occ config:app:set docindex ocr_token --value=<the same token as in the secret> --sensitive
occ config:app:set docindex mounts --value=/mnt/data,/mnt/documents
occ config:app:set docindex ocr_timeout --value=600
```

`--sensitive` on the token is not optional: without it the value is stored in
plain text in `oc_appconfig` and `occ config:app:get docindex ocr_token`
prints it. The app's own settings screen always stores it as sensitive.

`mounts` is the list of host paths that may be indexed. A file outside the
list is not indexed — it is stored as *skipped* with the reason, so the state
is visible instead of silent. Leave the setting empty to allow every storage
the user can reach.

The same values can be edited in *Administration settings → OCR Search*.

---

## 4. Indexing

New and changed files are queued by the app's file listener and picked up by
the background job. Files that arrive outside Nextcloud are found by the
reconcile job, which scans the allowed storages every ten minutes.

For an existing collection:

```bash
occ docindex:index                      # queue everything
occ docindex:process --max-runtime 3600 # work for at most one hour
occ docindex:status
```

`docindex:index` only queues; the backlog it creates is processed by
`docindex:process` alone, never by the background job, so the load can be
scheduled.

---

## 5. Verifying a deployment

```bash
# the service answers
kubectl --context <cluster> -n docindex exec deploy/docindex-sidecar -- \
  wget -qO- http://127.0.0.1:8080/healthz

# the app sees the service
occ docindex:status
# service: yes

# the app is enabled and its files are the new ones
occ app:list | grep docindex
grep max-version /var/www/html/custom_apps/docindex/appinfo/info.xml

# a known document is found
# (the unified search provider is "docindex"; results are in ocs.data.entries[])
curl -u "<user>:<app password>" \
  -H "OCS-APIRequest: true" -H "Accept: application/json" \
  "https://<nextcloud>/ocs/v2.php/search/providers/docindex/search?term=<urlencoded term>"
```

The last one is worth doing on every deployment: it proves the whole chain —
queue, OCR, normalisation, search — rather than only that the app is enabled.

---

## 6. Releasing a new app version

```bash
# 1. bump <version> in appinfo/info.xml — without this the migration and the
#    repair steps do not run
# 2. push, let the CI build the images
# 3. publish a new image tag
gh workflow run docindex.yml -R <owner>/<repo> -f tag=<new-tag>
# 4. point values.yaml at the new tag
# 5. deploy
helm --kube-context <cluster> upgrade nextcloud -n nextcloud --reuse-values --atomic --wait
```

**The image tag must be new.** With `imagePullPolicy: IfNotPresent` the node
keeps the image it already has, even if the same tag was rebuilt — the
deployment succeeds and the old code keeps running. After the deployment,
check that the new code is really there:

```bash
kubectl --context <cluster> -n nextcloud exec deploy/nextcloud -c nextcloud -- \
  grep -n '<version>' /var/www/html/custom_apps/docindex/appinfo/info.xml
```

---

## 7. Upgrading Nextcloud

A Nextcloud upgrade does **not** need an app upgrade as long as the new
Nextcloud version is still within the app's `<nextcloud max-version>` range.
The Nextcloud core checks every enabled app during `occ upgrade` and disables
the ones that do not declare support for the new version:

```php
// lib/private/Updater.php
if (!isAppCompatible($version, $info)) {
    $this->appManager->disableApp($app, true);   // "Disabled incompatible app: docindex"
}
```

So the rule is:

| Nextcloud upgrade | What to do |
| --- | --- |
| Same major version (35.0.3 → 35.0.4) | nothing; the app tag stays as it is |
| New major version (35 → 36) | **first** raise `max-version` in `appinfo/info.xml`, bump `<version>`, publish a new app image and deploy it, **then** upgrade Nextcloud |

If the order is reversed the app is disabled, its background job stops and new
files are no longer indexed. Uploading and reading keep working, and the
existing index stays in the database; after the app is fixed and deployed it
can be switched on again with `occ app:enable docindex`.

The index itself is not touched by a Nextcloud upgrade: the app's table is
`docindex_index` and the core only migrates its own tables. The files do not
have to be recognised again.

---

## Pitfalls

| Symptom | Cause | Fix |
| --- | --- | --- |
| The deployment succeeds but the old code runs | `imagePullPolicy: IfNotPresent` with an unchanged tag | publish and use a **new** tag |
| A large PDF stays *pending* forever | the app gave up before the service answered | raise `ocr_timeout` (default 600 s) |
| Files copied onto the host are never indexed | the whitelist does not cover that path, or the reconcile job is not running | check `mounts`; the reconcile job needs the storages to be mounted for the user |
| `occ` reports "not due" for a background job | the job is not scheduled yet | `occ background-job:execute --force-execute <job>` |
| The app is gone after a Nextcloud upgrade | `max-version` did not include the new version | raise it, release a new app version, `occ app:enable docindex` |
| `kubectl exec` picks the wrong container | the pod has init containers | add `-c nextcloud` |
| The OCR token is printed by `occ config:app:get` | the value is not marked sensitive on that version | the `ProtectToken` repair step marks it; run `occ maintenance:repair --include-expensive` |

---

## Invariants

1. **The app version is the version in `appinfo/info.xml`, not the image tag.**
   Bump it with every change, or the migrations and repair steps never run.
2. **Every release uses a new image tag.** Otherwise the node serves the old
   image and nothing complains.
3. **Verify by looking at the running instance**, not by trusting that the
   deployment command returned success: check the version in the file, run
   `occ docindex:status`, and search for a word you know is in an indexed
   file.
