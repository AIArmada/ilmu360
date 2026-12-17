#!/usr/bin/env bash
set -uo pipefail

pull_timeout="${REGISTRY_PULL_TIMEOUT:-120}"
op_timeout="${REGISTRY_OP_TIMEOUT:-60}"
pull_attempts="${REGISTRY_PULL_ATTEMPTS:-2}"
retry_delay="${REGISTRY_RETRY_DELAY_SECONDS:-5}"

log() {
    printf 'registry-preflight: %s\n' "$*" >&2
}

host_architecture() {
    case "$(uname -m)" in
        x86_64 | amd64) printf 'amd64\n' ;;
        aarch64 | arm64) printf 'arm64\n' ;;
        *) uname -m ;;
    esac
}

expected_architecture="$(host_architecture)"

resolve_image() {
    local kind="$1" tag="$2"
    local -a candidates=(
        "public.ecr.aws/docker/library/${kind}:${tag}"
        "docker.io/library/${kind}:${tag}"
    )
    local ref attempt pulled pull_error candidate_repo candidate_digest repo_digests image image_os image_arch version_output
    for ref in "${candidates[@]}"; do
        pulled=0
        for ((attempt = 1; attempt <= pull_attempts; attempt++)); do
            log "pulling ${ref} (attempt ${attempt}/${pull_attempts})"
            if pull_error="$(timeout "${pull_timeout}" docker pull "${ref}" 2>&1 >/dev/null)"; then
                pulled=1
                break
            fi
            log "pull failed for ${ref} (attempt ${attempt}/${pull_attempts}): $(printf '%s' "${pull_error}" | tr '\n' ' ' | cut -c1-400)"
            if ((attempt < pull_attempts)); then
                sleep "${retry_delay}"
            fi
        done
        if ((pulled != 1)); then
            continue
        fi

        repo_digests="$(timeout "${op_timeout}" docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "${ref}" 2>/dev/null || true)"
        image=""
        while IFS= read -r repo_digest; do
            [[ -n "${repo_digest}" ]] || continue
            candidate_repo="${repo_digest%@*}"
            candidate_digest="${repo_digest##*@}"
            [[ "${candidate_digest}" =~ ^sha256:[0-9a-f]{64}$ ]] || continue
            if [[ "${ref}" == public.ecr.aws/* ]]; then
                [[ "${candidate_repo}" == "public.ecr.aws/docker/library/${kind}" ]] || continue
            else
                if [[ "${candidate_repo}" == "${kind}" ]]; then
                    candidate_repo="docker.io/library/${kind}"
                fi
                [[ "${candidate_repo}" == "docker.io/library/${kind}" ]] || continue
            fi
            image="${candidate_repo}@${candidate_digest}"
            break
        done <<< "${repo_digests}"
        if [[ -z "${image}" ]]; then
            log "rejecting ${ref}: no matching RepoDigests entry"
            continue
        fi

        image_os="$(timeout "${op_timeout}" docker image inspect --format '{{.Os}}' "${image}" 2>/dev/null || true)"
        image_arch="$(timeout "${op_timeout}" docker image inspect --format '{{.Architecture}}' "${image}" 2>/dev/null || true)"
        if [[ "${image_os}" != "linux" ]] || [[ "${image_arch}" != "${expected_architecture}" ]]; then
            log "rejecting ${image}: platform ${image_os}/${image_arch}, expected linux/${expected_architecture}"
            continue
        fi

        case "${kind}" in
            postgres)
                version_output="$(timeout "${op_timeout}" docker run --rm --pull=never "${image}" postgres --version 2>/dev/null || true)"
                if [[ ! "${version_output}" =~ PostgreSQL\)\ 19\. ]]; then
                    log "rejecting ${image}: unexpected version output '${version_output}'"
                    continue
                fi
                if ! timeout "${op_timeout}" docker run --rm --pull=never --entrypoint sh "${image}" -c 'test -x /usr/bin/apt-get && grep -qi debian /etc/os-release' >/dev/null 2>&1; then
                    log "rejecting ${image}: Debian apt-get is not available for the PostGIS install"
                    continue
                fi
                ;;
            redis)
                version_output="$(timeout "${op_timeout}" docker run --rm --pull=never "${image}" redis-server --version 2>/dev/null || true)"
                if [[ ! "${version_output}" =~ Redis\ server\ v=8\. ]]; then
                    log "rejecting ${image}: unexpected version output '${version_output}'"
                    continue
                fi
                ;;
        esac

        printf '%s\n' "${image}"
        return 0
    done

    return 1
}

postgres_image="$(resolve_image postgres 19)" || {
    log "failed to resolve an official postgres:19 image from ECR or Docker Hub"
    exit 1
}
redis_image="$(resolve_image redis 8)" || {
    log "failed to resolve an official redis:8 image from ECR or Docker Hub"
    exit 1
}

log "selected postgres_image=${postgres_image}"
log "selected redis_image=${redis_image}"

if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
    printf 'postgres_image=%s\n' "${postgres_image}" >> "${GITHUB_OUTPUT}"
    printf 'redis_image=%s\n' "${redis_image}" >> "${GITHUB_OUTPUT}"
fi

printf 'postgres_image=%s\n' "${postgres_image}"
printf 'redis_image=%s\n' "${redis_image}"
