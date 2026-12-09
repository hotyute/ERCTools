"""Render one DXF layout for the Hub's existing PNG viewer."""

import math
import os
import sys


def limit_resources():
    if sys.platform.startswith("linux"):
        import resource

        memory = 1024 * 1024 * 1024
        resource.setrlimit(resource.RLIMIT_AS, (memory, memory))
        resource.setrlimit(resource.RLIMIT_CPU, (20, 20))
        output_size = 12 * 1024 * 1024
        resource.setrlimit(resource.RLIMIT_FSIZE, (output_size, output_size))


def render(input_path, output_path):
    os.environ["MPLBACKEND"] = "Agg"
    os.environ["OPENBLAS_NUM_THREADS"] = "1"
    try:
        import ezdxf
        from ezdxf.addons.drawing import Frontend, RenderContext
        from ezdxf.addons.drawing.config import BackgroundPolicy, Configuration, ImagePolicy
        from ezdxf.addons.drawing.matplotlib import MatplotlibBackend
        from matplotlib.backends.backend_agg import FigureCanvasAgg
        from matplotlib.figure import Figure
    except ImportError:
        return 3

    try:
        document = ezdxf.readfile(input_path)
        configuration = Configuration(
            background_policy=BackgroundPolicy.WHITE,
            image_policy=ImagePolicy.IGNORE,
            hatching_timeout=10,
        )
        layouts = [document.modelspace(), *(layout for layout in document.layouts if not layout.is_modelspace)]
        for layout in layouts:
            if not len(layout):
                continue
            figure = Figure(dpi=160, facecolor="white")
            FigureCanvasAgg(figure)
            axes = figure.add_axes([0, 0, 1, 1])
            axes.margins(0.02)
            Frontend(RenderContext(document), MatplotlibBackend(axes), configuration).draw_layout(layout)
            if not axes.has_data():
                continue
            left, right = axes.get_xlim()
            bottom, top = axes.get_ylim()
            width, height = right - left, top - bottom
            if not all(math.isfinite(side) and side > 0 for side in (width, height)):
                continue
            scale = 3200 / max(width, height)
            figure.set_size_inches(max(128, round(width * scale)) / figure.dpi,
                                   max(128, round(height * scale)) / figure.dpi)
            figure.savefig(output_path, format="png", facecolor="white")
            return 0
    except (ezdxf.DXFError, OSError, ValueError):
        return 2
    return 2


if __name__ == "__main__":
    limit_resources()
    sys.exit(render(*sys.argv[1:]))
