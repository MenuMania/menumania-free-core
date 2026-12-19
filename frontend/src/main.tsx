import React from "react";
import ReactDOM from "react-dom/client";
import App from "./App";
import GuestMenu from "./guest-menu/GuestMenu";
import "./styles.css";
import "glisse/styles.css";

const isGuestMenu = window.location.pathname === "/menu" || window.location.pathname === "/menu/";

ReactDOM.createRoot(document.getElementById("root")!).render(
  <React.StrictMode>
    {isGuestMenu ? <GuestMenu /> : <App />}
  </React.StrictMode>
);
