# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `Renderer::render()` and `Renderer::stream()` set the response `Content-Type` from the template name.
- `stream()` renders a Twig template on demand and returns the batched fragments as `Thesis\Http\BodyReader\Chunks`.
- With `use_yield` enabled, Twig's `{% flush %}` tag ends a chunk early.
