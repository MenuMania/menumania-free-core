import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import App from "./App";

describe("merchant panel shell", () => {
  it("shows a clear host configuration state when no adapter is provided", () => {
    render(<App />);
    expect(screen.getByRole("heading", { name: "منوی کافه" })).toBeTruthy();
    expect(screen.getByText("اتصال میزبان هنوز پیکربندی نشده است")).toBeTruthy();
  });
});
