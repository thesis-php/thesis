# Changelog

This changelog records notable changes to the package.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Start and stop a group of TCP workers with `Thesis\Cluster` and `Thesis\Cluster\Worker`.
- Serve multiple TCP addresses with the same workers. Select each listener by its index in the bind list.
- Choose round robin, least connections or a shared TCP port and optionally pin workers to individual CPUs.
