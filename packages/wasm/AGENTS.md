## Invariants that must not be broken

- Exercise the PHP CLI in a browser worker. Run the same probe on native PHP as a control.
- Start the longer timer first and check completion order on the system clock.

## Decisions

- Emscripten provides ucontext.h without getcontext. The Zend patch uses Emscripten fibers and
  keeps an Asyncify stack for each suspended C stack, including the main context.
- Use the libc allocator in the worker. Zend MM trims partial mmap regions, which fails in Emscripten.
- Optimize the Wasm stack instructions after Asyncify. Without this step the generated PHP scanners
  exceed V8's limit on locals per function.
