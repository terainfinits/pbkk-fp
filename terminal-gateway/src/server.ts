import "dotenv/config";

import http from "node:http";
import { setupWebSocket } from "./websocket.js";
import {
    cleanupOrphanedTerminals,
    isDockerAvailable,
    isDockerUnavailableError,
} from "./docker.js";

const host = process.env.TERMINAL_HOST ?? "127.0.0.1";
const port = Number(process.env.PORT ?? 8081);

async function startServer() {
    try {
        await cleanupOrphanedTerminals();
    } catch (error) {
        if (isDockerUnavailableError(error)) {
            console.warn(
                "Docker daemon is not reachable at startup; terminal gateway will stay up in degraded mode until Docker is available.",
            );
        } else {
            console.warn("Orphaned terminal cleanup skipped:", error);
        }
    }

    const server = http.createServer(async (req, res) => {
        if (req.url === "/health") {
            const dockerReady = await isDockerAvailable();

            res.writeHead(200, {
                "Content-Type": "application/json",
            });

            res.end(
                JSON.stringify({
                    status: dockerReady ? "ok" : "degraded",
                    docker: dockerReady,
                }),
            );
            return;
        }

        res.writeHead(404);
        res.end();
    });

    setupWebSocket(server);

    server.listen(port, host, () => {
        console.log(`Terminal gateway listening on ${host}:${port}`);
    });
}

startServer().catch((error) => {
    console.error("Failed to start terminal gateway:", error);
    process.exit(1);
});
