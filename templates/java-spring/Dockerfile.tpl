# DeployPilot Approved Immutable Template: java-spring
FROM maven:3.9-eclipse-temurin-21-alpine AS builder
WORKDIR /src
COPY {{ROOT_DIR}}/ ./
RUN mvn -B -q -DskipTests package && cp $(ls target/*.jar | grep -v '\\.original$' | head -n 1) /tmp/app.jar

FROM eclipse-temurin:21-jre-alpine
WORKDIR /app
ENV PORT={{PORT}} HOME=/tmp
COPY --from=builder --chown=65532:65532 /tmp/app.jar /app/app.jar
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD ["java", "-Xmx256m", "-Dserver.port={{PORT}}", "-jar", "/app/app.jar"]
