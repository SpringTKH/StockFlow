---
description: "Use when creating or editing Mermaid diagrams in Markdown or standalone Mermaid files."
applyTo:
  - "**/*.md"
  - "**/*.mmd"
  - "**/*.mermaid"
---
# Mermaid Diagram Instructions

Use these instructions for Mermaid diagrams in Markdown documents and
standalone Mermaid files, not for unrelated code changes.

## Workflow

1. Determine the diagram type and generate Mermaid syntax. For an unfamiliar
   diagram type, consult the syntax documentation when available.
2. Put the diagram where it belongs:
   - If it belongs in an existing Markdown document, edit its Mermaid fenced
     code block directly.
   - Create a standalone `.mmd` file only when explicitly requested or when the
     diagram is intended to be maintained independently.
   - Do not create duplicate diagram files unnecessarily.
3. Validate the syntax, including the diagram declaration, arrow types, and
   balanced brackets. Use the Mermaid validator when available; otherwise,
   check the syntax directly without claiming the validator was run.
4. Preview the edited file using the appropriate method:
   - For standalone `.mmd` or `.mermaid` files, use **Mermaid: Preview Diagram**
     (`mermaidChart.preview`).
   - For Markdown documents containing Mermaid fences, use Markdown Preview.
   Report a diagram as rendered only after verifying the preview.

## Mermaid AI Skills Tools

Use these tools when they are available:

- `mermaid-diagram-validator` — validate Mermaid syntax.
- `mermaid-diagram-preview` — preview a standalone Mermaid diagram.
- `get-syntax-docs-mermaid` — look up syntax for an unfamiliar diagram type.

If a required tool is unavailable, generate and check Mermaid syntax without
claiming the tool was used or that a preview was verified. Do not require the
legacy `@mermaid-chart` Chat Participant; its commands are optional and may be
used only when actually available.

## VS Code Commands

Use only the commands listed here when available. Do not invent command IDs.

### Diagram editing
- **Create Diagram** (`mermaidChart.createMermaidFile`) — creates a demo flowchart and opens preview side by side.
- **Repair Diagram** (`mermaidChart.repairDiagram`) — Mermaid AI repair for the active diagram; uses Mermaid AI credits — tell the user before running.
- **Improve Diagram** (`mermaidChart.improveDiagram`) — uses Copilot / LM API; suggests layout + styling variants for the active diagram.

### Generate diagrams (GitHub Copilot required)
- **Generate Diagram from Code** (`mermaidChart.generateDiagramFromCode`)
- **Generate Cloud Diagram** (`mermaidChart.generateCloudDiagram`)
- **Generate ER Diagram** (`mermaidChart.generateERDiagram`)
- **Generate Docker Diagram** (`mermaidChart.generateDockerDiagram`)
- **Open AI Chat** (`mermaidChart.openCopilotChat`)

### Mermaid cloud
- **Login** (`mermaidChart.login`) / **Logout** (`mermaidChart.logout`)
- **Connect Diagram** (`mermaidChart.connectDiagramToMermaidChart`) — link a local diagram to Mermaid.
- **Sync Diagram** (`mermaidChart.syncDiagramWithMermaid`) — only for diagrams already connected (frontmatter has `id:`). Example:
  ```yaml
  ---
  id: cbd9e9ba-a2cb-47c5-a98e-8c28a753428d
  ---
  ```

### Review Mermaid Sync
For diagrams updated by the Mermaid GitHub Sync app (or pre-commit regenerate):
- **Review Mermaid Sync** (`mermaidChart.reviewAppCommits`) — start / open the review flow.
- **Regenerate with Mermaid AI** (`mermaidChart.regenerateDiagramWithMermaidAI`) — regenerate from source references.
Do not manually rewrite diagrams managed by this workflow. Accept/reject/diff UI actions stay in the extension UI.

### Install / update this pack
- **Mermaid: Install AI Skills…** (`mermaidChart.installAiSkills`)

## Optional legacy `@mermaid-chart` commands

Use these only if the legacy Chat Participant and the specific command are
actually available; they are not required.

| Command | Purpose |
|---|---|
| `/generate_diagram_from_code` | General diagram from any source file |
| `/generate_execution_sequence` | Sequence diagram from code flow |
| `/generate_er_diagram` | ER diagram from schema / models |
| `/generate_cloud_architecture_diagram` | Cloud / CI-CD architecture |
| `/generate_docker_diagram` | Architecture from Dockerfiles |
| `/generate_c4_topdown_architecture` | C4 top-down architecture |
| `/analyze_code_ownership` | Code ownership diagram |
| `/generate_dependency_diagram` | Dependency / security visualisation |

## Rules

1. Validate syntax before presenting a diagram; use the validator when
   available, otherwise check syntax directly.
2. Preview the file with Mermaid Preview for standalone Mermaid files or
   Markdown Preview for Markdown documents, and claim successful rendering
   only when verified.
3. Consult syntax documentation for unfamiliar diagram types when available.
4. Warn the user before Repair because it uses Mermaid AI credits.
5. Cooperate with the Sync workflow. Do not manually rewrite diagrams managed
   by synchronization; use the extension's review flow.

## Docs

More commands and features: https://marketplace.visualstudio.com/items?itemName=MermaidChart.vscode-mermaid-chart
