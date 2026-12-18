# DeployPilot Approved Immutable Template: go-http
FROM golang:1.24-alpine AS builder
WORKDIR /src
COPY {{ROOT_DIR}}/ ./
RUN CGO_ENABLED=0 GOOS=linux go build -trimpath -ldflags="-s -w" -o /out/server .

FROM alpine:3.20
WORKDIR /app
ENV PORT={{PORT}} HOME=/tmp
COPY --from=builder --chown=65532:65532 /out/server /app/server
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD ["/app/server"]
