# DeployPilot Approved Immutable Template: aspnet-core
FROM mcr.microsoft.com/dotnet/sdk:8.0-alpine AS builder
WORKDIR /src
COPY {{ROOT_DIR}}/ ./
RUN dotnet publish -c Release -o /out --nologo

FROM mcr.microsoft.com/dotnet/aspnet:8.0-alpine
WORKDIR /app
ENV ASPNETCORE_URLS=http://0.0.0.0:{{PORT}} DOTNET_SYSTEM_GLOBALIZATION_INVARIANT=1 HOME=/tmp
COPY --from=builder --chown=65532:65532 /out ./
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD ["sh", "-c", "DLL=$(ls *.deps.json | head -n 1 | sed 's/\\.deps\\.json$/.dll/'); exec dotnet \"$DLL\""]
