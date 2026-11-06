# StockFlow - Agent Instructions

## 1. Project Overview

StockFlow is a personal software development project focused on building an Inventory and Order Management System.

The project aims to demonstrate practical software engineering skills suitable for Junior Backend / Software Engineer positions.

The development process also focuses on learning and applying AI-assisted software development workflows.

## 2. Planned Technology Stack

- Backend: PHP 8.4 and Laravel
- Frontend: React and TypeScript
- Build Tool: Vite
- Database: MySQL (final database version and configuration to be confirmed)
- Version Control: Git and GitHub

Do not assume that all technologies have already been installed or configured.

## 3. Project Structure

- `backend/` - Backend application
- `frontend/` - Frontend application
- `docs/` - Project documentation
- `AGENTS.md` - Instructions for AI coding agents
- `README.md` - Project overview

## 4. Development Principles

- Follow established framework conventions and coding standards.
- Write clean, readable, and maintainable code.
- Validate all user inputs on the backend.
- Protect sensitive information, credentials, and environment variables.
- Use appropriate error handling.
- Write tests for important business logic.
- Avoid unnecessary dependencies and over-engineering.
- Keep backend and frontend responsibilities clearly separated.

## 5. AI Agent Working Rules

### Before Making Changes

- Inspect the existing project structure and relevant files before making changes.
- Understand the existing implementation before modifying it.
- For large changes, explain the proposed approach and affected files before implementation.
- Ask for clarification when requirements are ambiguous.

### During Development

- Do not modify unrelated files.
- Do not install, upgrade, or remove dependencies without user approval.
- Do not perform destructive database operations or change database schemas without user approval.
- Do not introduce new architectural decisions without discussing them first.
- Follow the existing project conventions.

### Testing and Verification

- Run relevant tests after implementation when appropriate.
- Report the actual commands executed and their results.
- Never claim that tests passed unless they were actually executed successfully.
- Clearly distinguish between verified results and assumptions.

### Security

- Never hardcode passwords, API keys, tokens, or other secrets.
- Never commit `.env` files or sensitive credentials.
- Use `.env.example` for documenting required environment variables without real secrets.
- Apply backend-side validation and authorization for protected operations.

### Communication

- Explain the implementation plan before major changes.
- Summarize modified files and important decisions after implementation.
- Highlight potential risks, limitations, and unresolved questions.
- Request user confirmation before major architectural changes.

## 6. Current Development Status

The project is currently in its initial setup and planning stage.

No backend or frontend application has been implemented yet.

Do not start implementing business features until the requirements and architecture have been reviewed and approved by the user.