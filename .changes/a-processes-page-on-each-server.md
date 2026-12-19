---
type: added
---
A `Processes` page on each server that shows the CPU and memory of every container and the 300 busiest host processes with usage bars, linked to the resource that runs it

- Team admins can investigate a container or process, and start, stop, restart, or kill it, also through the API (`/api/v1/servers/{uuid}/processes`) and the MCP tool `manage_server_processes`
